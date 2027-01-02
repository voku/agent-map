// Finds what a new name for one TypeScript/JavaScript function changes, for voku/agent-map. It writes no file.
//
// Protocol: one JSON request on stdin, one JSON response on stdout.
//   request:  {"root": "/abs/project", "file": "src/a.ts", "name": "total", "newName": "sum", "files": ["src/a.ts", ...], "compiler": "/abs/.../typescript"}
//   response: {"places": [{"file": "src/b.ts", "at": 120, "text": "total: sum"}, ...],  the byte of the old name, and what takes its place
//              "unclear": [{"file": "src/c.ts", "line": 7, "why": "..."}, ...],  places that can use the function and keep the old name
//              "problems": ["..."]}  why not; then the places do not count
//
// The compiler does not look whether the new name is free. So it is asked again with the new text in memory: the function
// must then be used at the same places, no more and no less, and no file may have an error that it did not have before.

import fs from 'node:fs';
import { absolute, declaredName, fail, groups, request, root, service, ts } from './project.mjs';

const OPTIONS = { providePrefixAndSuffixTextForRename: true, allowRenameOfImportPath: false };
const relative = (file) => (file.startsWith(root + '/') ? file.slice(root.length + 1) : file);

/** @returns {Map<string, {file: string, start: number, text: string}> | null} null when the file does not declare the name */
function placesOf(compiler, name, newName) {
    const source = compiler.getProgram().getSourceFile(absolute(request.file));
    const declared = source === undefined ? null : declaredName(source, name);
    if (declared === null) {
        return null;
    }
    const found = new Map();
    for (const { fileName, textSpan, prefixText = '', suffixText = '' } of compiler.findRenameLocations(source.fileName, declared.getStart(source), false, false, OPTIONS) ?? []) {
        found.set(fileName + ':' + textSpan.start, { file: fileName, start: textSpan.start, text: prefixText + newName + suffixText, at: prefixText.length });
    }

    return found;
}

const MOCKS = ['mock', 'doMock', 'unstable_mockModule'];

/** `{ total } = shop`, also inside of another pattern, in an array or in a loop. */
function isAssigned(literal) {
    let node = literal;
    while (ts.isPropertyAssignment(node.parent) || ts.isSpreadAssignment(node.parent) || ts.isObjectLiteralExpression(node.parent) || ts.isArrayLiteralExpression(node.parent) || ts.isSpreadElement(node.parent) || ts.isParenthesizedExpression(node.parent)) {
        node = node.parent;
    }

    return ts.isBinaryExpression(node.parent) ? node.parent.left === node && node.parent.operatorToken.kind === ts.SyntaxKind.EqualsToken
        : ts.isForOfStatement(node.parent) && node.parent.initializer === node;
}

/**
 * Where the name can be this function without the compiler knowing: a property of a value that has no type or takes any name,
 * an import that it cannot follow, and what a test puts in place of a module. And where the program asks for the name itself,
 * which the rename changes: `total.name` and `'total' in cart`. Places that are renamed are in it too.
 */
function unclearIn(program, source) {
    const checker = program.getTypeChecker();
    const declaring = program.getSourceFile(absolute(request.file));
    const declared = declaring === undefined ? null : declaredName(declaring, request.name);
    const found = [];
    // A place is the name itself, as in a rename: without the quote of a text.
    const add = (name, why) => found.push({ start: name.getStart(source) + (ts.isStringLiteralLike(name) ? 1 : 0), line: source.getLineAndCharacterOfPosition(name.getStart(source)).line + 1, why });
    const isWanted = (name) => name !== undefined && (ts.isIdentifier(name) || ts.isStringLiteralLike(name)) && name.text === request.name;
    const isFunction = (symbol) => {
        const one = symbol !== undefined && (symbol.flags & ts.SymbolFlags.Alias) !== 0 ? checker.getAliasedSymbol(symbol) : symbol;

        return declared !== null && one?.declarations?.some((each) => each.getSourceFile() === declaring && ts.getNameOfDeclaration(each) === declared) === true;
    };
    const typeOf = (value) => checker.getNonNullableType(checker.getTypeAtLocation(value));
    /** What the value has by this name. */
    const member = (value) => checker.getPropertyOfType(checker.getApparentType(typeOf(value)), request.name);
    const AS_TEXT = 'This is the name of the function as a text, and the compiler does not rename it here.';
    const typesOf = (value) => {
        const type = typeOf(value);

        return type.isUnion() ? type.types : [type];
    };
    /** `total.name`, also of a variable that holds the function. */
    const ownName = (name, value) => {
        if (name !== undefined && (ts.isIdentifier(name) || ts.isStringLiteralLike(name)) && name.text === 'name' && typesOf(value).some((one) => isFunction(one.symbol))) {
            add(name, 'This is the name of the function at runtime, and it changes with the rename.');
        }
    };
    /** `'total' in cart` */
    const askedIn = (key, value) => {
        // `export { total } from './cart'` becomes `export { sum as total }`, so the module keeps the name.
        const changes = (symbol) => symbol !== undefined && (symbol.flags & ts.SymbolFlags.Alias) === 0 && isFunction(symbol);
        if ((typeOf(value).flags & ts.TypeFlags.Any) !== 0) {
            add(key, 'The compiler does not know this ' + request.name + ', so it can be this function.');
        } else if (typesOf(value).some((one) => changes(checker.getPropertyOfType(one, request.name)))) {
            add(key, AS_TEXT);
        }
    };
    /** `const key = 'total'; cart[key]` */
    const isKey = (key) => {
        const type = key === undefined || ts.isStringLiteralLike(key) ? undefined : checker.getTypeAtLocation(key);

        return type?.isStringLiteral() === true && type.value === request.name;
    };
    const property = (name, symbol) => {
        if (symbol === undefined || symbol.name === '__index') {
            add(name, 'The compiler does not know this ' + request.name + ', so it can be this function.');
        } else if (isFunction(symbol)) {
            add(name, 'This is the function, and the compiler does not rename it here.');
        }
    };
    const inMock = (node) => {
        if (ts.isObjectLiteralElementLike(node) && isWanted(node.name)) {
            add(node.name, 'A mock of a module has a ' + request.name + ', which can stand for this function.');
        }
        ts.forEachChild(node, inMock);
    };
    const visit = (node) => {
        if (ts.isPropertyAccessExpression(node) && isWanted(node.name)) {
            property(node.name, checker.getSymbolAtLocation(node.name));
        } else if (ts.isElementAccessExpression(node) && isWanted(node.argumentExpression)) {
            property(node.argumentExpression, checker.getSymbolAtLocation(node.argumentExpression));
        } else if (ts.isElementAccessExpression(node) && isKey(node.argumentExpression)) {
            property(node.argumentExpression, member(node.expression));
        } else if (ts.isBindingElement(node) && ts.isObjectBindingPattern(node.parent) && isWanted(node.propertyName ?? node.name)) {
            property(node.propertyName ?? node.name, member(node.parent));
        } else if ((ts.isPropertyAssignment(node) || ts.isShorthandPropertyAssignment(node)) && isWanted(node.name) && isAssigned(node.parent)) {
            property(node.name, checker.getPropertySymbolOfDestructuringAssignment(node.name));
        } else if ((ts.isImportSpecifier(node) || (ts.isExportSpecifier(node) && node.parent.parent.moduleSpecifier !== undefined)) && isWanted(node.propertyName ?? node.name)) {
            const symbol = checker.getSymbolAtLocation(node.name);
            if (symbol === undefined || ((symbol.flags & ts.SymbolFlags.Alias) !== 0 && checker.getAliasedSymbol(symbol).declarations === undefined)) {
                add(node.propertyName ?? node.name, 'The compiler does not find the module, so ' + request.name + ' can be this function.');
            }
        }
        if (ts.isPropertyAccessExpression(node)) {
            ownName(node.name, node.expression);
        } else if (ts.isElementAccessExpression(node)) {
            ownName(node.argumentExpression, node.expression);
        } else if (ts.isBindingElement(node) && ts.isObjectBindingPattern(node.parent)) {
            ownName(node.propertyName ?? node.name, node.parent);
        } else if (ts.isBinaryExpression(node) && node.operatorToken.kind === ts.SyntaxKind.EqualsToken && ts.isObjectLiteralExpression(node.left)) {
            node.left.properties.forEach((one) => ownName(one.name, node.right));
        } else if (ts.isBinaryExpression(node) && node.operatorToken.kind === ts.SyntaxKind.InKeyword && (isWanted(node.left) ? ts.isStringLiteralLike(node.left) : isKey(node.left))) {
            askedIn(node.left, node.right);
        } else if (ts.isCallExpression(node) && ts.isPropertyAccessExpression(node.expression) && node.expression.name.text === 'hasOwnProperty' && node.arguments.length === 1 && ts.isStringLiteralLike(node.arguments[0]) && isWanted(node.arguments[0])) {
            askedIn(node.arguments[0], node.expression.expression);
        }
        if (ts.isCallExpression(node) || ts.isNewExpression(node)) {
            // `spyOn(cart, 'total')`: only TypeScript that asks for a key of the value finds an error there.
            for (const text of (node.arguments ?? []).filter((one) => ts.isStringLiteralLike(one) && isWanted(one))) {
                if (node.arguments.some((one) => one !== text && isFunction(member(one)))) {
                    add(text, AS_TEXT);
                }
            }
        }
        if (ts.isCallExpression(node) && ts.isPropertyAccessExpression(node.expression) && MOCKS.includes(node.expression.name.text)) {
            node.arguments.slice(1).forEach(inMock);
        }
        ts.forEachChild(node, visit);
    };
    visit(source);

    return found;
}

const isOwn = (source) => source.fileName.startsWith(root + '/') && !source.fileName.includes('/node_modules/') && !source.isDeclarationFile;

/**
 * The errors of the code of the project, or of some of its files. A file that does not change can have a new one too.
 * Each has its place: one that goes away must not hide a new one of the same kind.
 */
function errorsOf(compiler, files = null, placeOf = (file, at) => at) {
    const errors = new Map();
    for (const source of compiler.getProgram().getSourceFiles()) {
        if (files === null ? isOwn(source) : files.has(source.fileName)) {
            for (const error of compiler.getSemanticDiagnostics(source.fileName)) {
                const key = source.fileName + ':' + error.code + ':' + placeOf(source.fileName, error.start ?? 0);
                const before = errors.get(key);
                errors.set(key, { file: source.fileName, count: (before?.count ?? 0) + 1, text: before?.text ?? relative(source.fileName) + ':' + (source.getLineAndCharacterOfPosition(error.start ?? 0).line + 1) + ': ' + ts.flattenDiagnosticMessageText(error.messageText, ' ') });
            }
        }
    }

    return errors;
}

const changes = new Map();
const unclear = new Map();
const problems = new Set();
const asked = [];
for (const [config, files] of groups) {
    const compiler = service(config, files);
    const program = compiler.getProgram();
    const found = placesOf(compiler, request.name, request.newName);
    for (const source of program.getSourceFiles()) {
        if (isOwn(source)) {
            for (const { start, line, why } of unclearIn(program, source)) {
                unclear.set(source.fileName + ':' + start, { file: relative(source.fileName), line, why });
            }
        }
    }
    if (found === null) {
        compiler.dispose();
        continue;
    }
    if (found.size === 0) {
        problems.add('TypeScript cannot rename ' + request.name + '.');
    }
    for (const [place, change] of found) {
        if (!change.file.startsWith(root + '/') || change.file.includes('/node_modules/')) {
            problems.add('The name is also used in ' + relative(change.file) + ', which is no code of this project.');
        } else if (changes.has(place) && changes.get(place).text !== change.text) {
            problems.add('Two configurations need another text at the same place of ' + relative(change.file) + '.');
        }
        changes.set(place, { ...change, source: program.getSourceFile(change.file).text });
    }
    asked.push([config, files, new Set(found.keys())]);
    compiler.dispose();
}
/** Files with code of which the compiler reads nothing. */
const pages = ts.sys.readDirectory(root, ['.vue', '.svelte', '.astro', '.html'], ['**/node_modules', '**/vendor', '**/.*/**']);
const word = '(?<![\\w$])' + request.name.replaceAll('$', '\\$&') + '(?![\\w$])';
/** An import, an export, a call, a part of something else (`cart.total`, `cart['total']`) and `{ total } = cart`. */
const used = new RegExp([
    '\\b(?:import|export)\\b[^;\'"]*\\{[^}]*' + word + '[^}]*\\}\\s*from\\b',
    word + '\\s*\\(',
    '\\.' + word,
    '\\[\\s*([\'"`])' + word + '\\1\\s*\\]',
    '\\{[^{}]*' + word + '[^{}]*\\}\\s*=(?![=>])',
].join('|'));
/** `.total` is a class in a stylesheet. */
const withoutStyles = (text) => text.replace(/<style\b[^>]*>[\s\S]*?<\/style\s*>/gi, (style) => style.replace(/[^\n]/g, ' '));
for (const file of pages) {
    const match = used.exec(withoutStyles(ts.sys.readFile(file) ?? ''));
    if (match !== null) {
        unclear.set(file, { file: relative(file), line: match.input.slice(0, match.index).split('\n').length, why: 'It uses a ' + request.name + ', and the compiler does not read this file.' });
    }
}
if (asked.length === 0) {
    fail(request.file + ' does not declare ' + request.name + ' at the moment.');
}

const texts = new Map();
/** Where a place of a file stands after the change. */
const afterChange = (file, at) => [...changes.values()].filter((change) => change.file === file && change.start < at).reduce((place, change) => place + change.text.length - request.name.length, at);
/** Where each changed place stands after the change. */
const moved = new Map();
for (const file of new Set([...changes.values()].map((change) => change.file))) {
    const inFile = [...changes].filter(([, change]) => change.file === file).sort(([, a], [, b]) => a.start - b.start);
    let text = '';
    let end = 0;
    for (const [place, change] of inFile) {
        text += change.source.slice(end, change.start);
        moved.set(place, file + ':' + (text.length + change.at));
        text += change.text;
        end = change.start + request.name.length;
    }
    texts.set(file, text + inFile[0][1].source.slice(end));
}
for (const [config, files, places] of problems.size === 0 ? asked : []) {
    const compiler = service(config, files, texts);
    const now = new Set(placesOf(compiler, request.newName, request.newName)?.keys() ?? []);
    const expected = new Set([...places].map((place) => moved.get(place)));
    const line = (place) => {
        const at = place.lastIndexOf(':');

        return relative(place.slice(0, at)) + ':' + ((texts.get(place.slice(0, at)) ?? compiler.getProgram().getSourceFile(place.slice(0, at))?.text ?? '').slice(0, Number(place.slice(at + 1))).split('\n').length);
    };
    for (const place of expected) {
        if (!now.has(place)) {
            problems.add('In ' + line(place) + ' ' + request.newName + ' would mean something else.');
        }
    }
    for (const place of now) {
        if (!expected.has(place)) {
            problems.add('There is already a ' + request.newName + ' in ' + line(place) + ', which would then mean this function.');
        }
    }
    const errors = problems.size === 0 ? errorsOf(compiler) : new Map();
    compiler.dispose();
    if (errors.size !== 0) {
        const old = service(config, files);
        const before = errorsOf(old, new Set([...errors.values()].map(({ file }) => file)), afterChange);
        old.dispose();
        for (const [key, { count, text }] of errors) {
            if (count > (before.get(key)?.count ?? 0)) {
                problems.add('The compiler then finds an error in ' + text);
            }
        }
    }
}

// The compiler counts UTF-16 units and leaves out the mark at the start of a file; the places are bytes of the file.
const marked = new Set();
for (const { file, source } of changes.values()) {
    const bytes = fs.readFileSync(file);
    const start = bytes[0] === 0xef && bytes[1] === 0xbb && bytes[2] === 0xbf ? marked.add(file) && 3 : 0;
    if (bytes.toString('utf8', start) !== source) {
        problems.add(relative(file) + ' is not encoded as UTF-8.');
    }
}

const order = (a, b) => (a.file < b.file ? -1 : a.file > b.file ? 1 : (a.at ?? a.line) - (b.at ?? b.line));
process.stdout.write(JSON.stringify({
    places: [...changes.values()].map(({ file, start, text, source }) => ({
        file: relative(file),
        at: (marked.has(file) ? 3 : 0) + Buffer.byteLength(source.slice(0, start)),
        text,
    })).sort(order),
    unclear: [...unclear].filter(([place]) => !changes.has(place)).map(([, one]) => one).sort(order),
    problems: [...problems].sort(),
}));

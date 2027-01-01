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

/** Where the name can be this function without the compiler knowing: on a value without a type, and in what a test puts in place of a module. */
function unclearIn(program, source) {
    const checker = program.getTypeChecker();
    const found = [];
    const add = (name, why) => found.push({ start: name.getStart(source), line: source.getLineAndCharacterOfPosition(name.getStart(source)).line + 1, why });
    const inMock = (node) => {
        if (ts.isObjectLiteralElementLike(node) && node.name?.text === request.name) {
            add(node.name, 'A mock of a module has a ' + request.name + ', which can stand for this function.');
        }
        ts.forEachChild(node, inMock);
    };
    const visit = (node) => {
        const name = ts.isPropertyAccessExpression(node) ? node.name
            : ts.isElementAccessExpression(node) && ts.isStringLiteralLike(node.argumentExpression) ? node.argumentExpression : null;
        if (name?.text === request.name && (checker.getTypeAtLocation(node.expression).flags & (ts.TypeFlags.Any | ts.TypeFlags.Unknown)) !== 0) {
            add(name, 'The value has no type, so ' + request.name + ' can be this function.');
        }
        if (ts.isCallExpression(node) && ts.isPropertyAccessExpression(node.expression) && MOCKS.includes(node.expression.name.text)) {
            node.arguments.slice(1).forEach(inMock);
        }
        ts.forEachChild(node, visit);
    };
    visit(source);

    return found;
}

/** The errors of the files that change, and of those with `export *`, where two exports of one name are an error. */
function errorsOf(compiler, files) {
    const errors = new Map();
    for (const source of compiler.getProgram().getSourceFiles()) {
        if (files.has(source.fileName) || (source.fileName.startsWith(root + '/') && !source.isDeclarationFile && source.statements.some((one) => ts.isExportDeclaration(one) && one.exportClause === undefined))) {
            for (const error of compiler.getSemanticDiagnostics(source.fileName)) {
                const key = source.fileName + ':' + error.code;
                const before = errors.get(key);
                errors.set(key, { count: (before?.count ?? 0) + 1, text: before?.text ?? relative(source.fileName) + ':' + (source.getLineAndCharacterOfPosition(error.start ?? 0).line + 1) + ': ' + ts.flattenDiagnosticMessageText(error.messageText, ' ') });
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
        if (source.fileName.startsWith(root + '/') && !source.fileName.includes('/node_modules/') && !source.isDeclarationFile) {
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
    asked.push([config, files, new Set(found.keys()), errorsOf(compiler, new Set([...found.values()].map(({ file }) => file)))]);
    compiler.dispose();
}
/** Files with code of which the compiler reads nothing. */
const pages = ts.sys.readDirectory(root, ['.vue', '.svelte', '.astro', '.html'], ['**/node_modules', '**/vendor', '**/.*/**']);
const imported = new RegExp('\\bimport\\b[^;\'"]*\\{[^}]*(?<![\\w$])' + request.name.replaceAll('$', '\\$&') + '(?![\\w$])[^}]*\\}\\s*from\\b');
for (const file of pages) {
    const match = imported.exec(ts.sys.readFile(file) ?? '');
    if (match !== null) {
        unclear.set(file, { file: relative(file), line: match.input.slice(0, match.index).split('\n').length, why: 'It imports a ' + request.name + ', and the compiler does not read this file.' });
    }
}
if (asked.length === 0) {
    fail(request.file + ' does not declare ' + request.name + ' at the moment.');
}

const texts = new Map();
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
for (const [config, files, places, errors] of problems.size === 0 ? asked : []) {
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
    for (const [key, { count, text }] of problems.size === 0 ? errorsOf(compiler, new Set(texts.keys())) : []) {
        if (count > (errors.get(key)?.count ?? 0)) {
            problems.add('The compiler then finds an error in ' + text);
        }
    }
    compiler.dispose();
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

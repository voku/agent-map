// Finds every use of one TypeScript/JavaScript declaration for voku/agent-map, with the language service of the compiler.
//
// Protocol: one JSON request on stdin, one JSON response on stdout.
//   request:  {"root": "/abs/project", "file": "src/a.ts", "name": "total" | "Cart::sum", "files": ["src/a.ts", ...], "compiler": "/abs/.../typescript"}
//   response: {"uses": [{"file": "src/b.ts", "line": 7}, ...]}, sorted, without the declaration itself and without imports
//
// Each file belongs to the nearest tsconfig.json or jsconfig.json, or to a configuration that one refers to. Every
// configuration is asked, with its own files and those of the map. A non-zero exit means no answer; the reason is on stderr.

import { createRequire } from 'node:module';
import fs from 'node:fs';
import path from 'node:path';

function fail(message) {
    process.stderr.write(message + '\n');
    process.exit(1);
}

const request = JSON.parse(fs.readFileSync(0, 'utf8'));
const root = fs.realpathSync(request.root).replaceAll(path.sep, '/');
const absolute = (file) => root + '/' + file;
let ts;
if (!fs.existsSync(request.compiler + '/package.json')) {
    fail('the "typescript" npm package is missing at ' + request.compiler + '.');
}
try {
    const { version } = JSON.parse(fs.readFileSync(path.join(request.compiler, 'package.json'), 'utf8'));
    if (Number.parseInt(version, 10) > 6) {
        // Its API finds the references of one file, and not those through a renamed import or a re-export.
        fail('TypeScript ' + version + ' gives no complete list of uses to other programs. Versions up to 6 do.');
    }
    ts = createRequire(import.meta.url)(request.compiler);
} catch (error) {
    fail('the "typescript" npm package at ' + request.compiler + ' could not be loaded: ' + String(error?.message ?? error).split('\n', 1)[0]);
}

/** @type {Map<string, any>} */
const configurations = new Map();

function configuration(file) {
    if (!configurations.has(file)) {
        const problems = [];
        const parsed = ts.getParsedCommandLineOfConfigFile(file, {}, { ...ts.sys, onUnRecoverableConfigFileDiagnostic: (problem) => problems.push(problem) });
        // Without its options imports lead nowhere, and uses would be missing. That it names no files (18002, 18003) is fine.
        const problem = parsed ? parsed.errors.find(({ code }) => code !== 18002 && code !== 18003) : (problems[0] ?? { messageText: 'unknown reason' });
        if (problem !== undefined) {
            fail(path.relative(root, file) + ' could not be read: ' + ts.flattenDiagnosticMessageText(problem.messageText, ' '));
        }
        configurations.set(file, { ...parsed, names: new Set(parsed.fileNames) });
    }

    return configurations.get(file);
}

function nearestConfiguration(file) {
    for (let directory = path.posix.dirname(file); directory === root || directory.startsWith(root + '/'); directory = path.posix.dirname(directory)) {
        for (const name of ['tsconfig.json', 'jsconfig.json']) {
            if (fs.existsSync(directory + '/' + name)) {
                return directory + '/' + name;
            }
        }
    }

    return '';
}

/** A configuration without files of its own only refers to those that have them. */
function holder(config, file, seen = new Set()) {
    if (config === '' || seen.has(config)) {
        return null;
    }
    seen.add(config);
    if (configuration(config).names.has(file)) {
        return config;
    }
    for (const reference of configuration(config).projectReferences ?? []) {
        const referred = ts.resolveProjectReferencePath(reference).replaceAll('\\', '/');
        const found = fs.existsSync(referred) ? holder(referred, file, seen) : null;
        if (found !== null) {
            return found;
        }
    }

    return null;
}

const groups = new Map();
for (const file of new Set([request.file, ...request.files].map(absolute))) {
    if (fs.existsSync(file)) {
        const nearest = nearestConfiguration(file);
        const config = holder(nearest, file) ?? nearest;
        groups.set(config, [...(groups.get(config) ?? []), file]);
    }
}

function service(config, files) {
    const { options, fileNames } = config === '' ? { options: { module: ts.ModuleKind.ESNext, moduleResolution: ts.ModuleResolutionKind.Bundler, target: ts.ScriptTarget.Latest }, fileNames: [] } : configuration(config);
    const names = [...new Set([...fileNames, ...files])];

    return ts.createLanguageService({
        ...ts.sys,
        useCaseSensitiveFileNames: () => ts.sys.useCaseSensitiveFileNames,
        getCompilationSettings: () => ({ ...options, allowJs: true, noEmit: true }),
        getScriptFileNames: () => names,
        getScriptVersion: () => '1',
        getScriptSnapshot: (file) => {
            const text = ts.sys.readFile(file);

            return text === undefined ? undefined : ts.ScriptSnapshot.fromString(text);
        },
        getCurrentDirectory: () => (config === '' ? root : path.posix.dirname(config)),
        getDefaultLibFileName: (used) => ts.getDefaultLibFilePath(used),
    }, registry);
}

const registry = ts.createDocumentRegistry();

/** The name in the declaration, which is what the compiler is asked about. */
function declaredName(source, wanted) {
    const [owner, member] = wanted.split('::');
    for (const statement of source.statements) {
        const declarations = ts.isVariableStatement(statement) ? statement.declarationList.declarations : [statement];
        for (const declaration of declarations) {
            const isDefault = declaration.modifiers?.some((modifier) => modifier.kind === ts.SyntaxKind.DefaultKeyword) ?? false;
            if (declaration.name?.text !== owner && !(owner === 'default' && declaration.name === undefined && isDefault)) {
                continue;
            }
            if (member === undefined) {
                return declaration.name ?? declaration.modifiers.find((modifier) => modifier.kind === ts.SyntaxKind.DefaultKeyword);
            }
            for (const one of declaration.members ?? []) {
                if (ts.isConstructorDeclaration(one) ? member === 'constructor' : (one.name?.text ?? one.name?.getText(source)) === member) {
                    return one.name ?? one.getChildren(source).find((child) => child.kind === ts.SyntaxKind.ConstructorKeyword);
                }
            }
        }
    }

    return null;
}

/** Whether the code uses the name here: an import or a local export list only passes it on, and a comment only mentions it. */
function isUse(source, position) {
    let node = source;
    for (let inner = node; inner !== undefined; inner = ts.forEachChild(node, (child) => (child.pos <= position && position < child.end ? child : undefined))) {
        node = inner;
        if (ts.isImportDeclaration(node) || (ts.isExportDeclaration(node) && node.moduleSpecifier === undefined)) {
            return false;
        }
    }

    return node.getStart(source) <= position;
}

const uses = new Map();
let declared = false;
for (const [config, files] of groups) {
    const compiler = service(config, files);
    const program = compiler.getProgram();
    const source = program.getSourceFile(absolute(request.file));
    const name = source === undefined ? null : declaredName(source, request.name);
    declared ||= name !== null;
    for (const { references } of name === null ? [] : (compiler.findReferences(source.fileName, name.getStart(source)) ?? [])) {
        for (const { fileName, textSpan, isDefinition } of references) {
            if (isDefinition || !fileName.startsWith(root + '/') || fileName.includes('/node_modules/')) {
                continue;
            }
            const used = program.getSourceFile(fileName);
            if (isUse(used, textSpan.start)) {
                const use = { file: fileName.slice(root.length + 1), line: used.getLineAndCharacterOfPosition(textSpan.start).line + 1 };
                uses.set(use.file + ':' + textSpan.start, { ...use, at: textSpan.start });
            }
        }
    }
    compiler.dispose();
}
if (!declared) {
    fail(request.file + ' does not declare ' + request.name + ' at the moment.');
}
process.stdout.write(JSON.stringify({
    uses: [...uses.values()].sort((a, b) => (a.file < b.file ? -1 : a.file > b.file ? 1 : a.at - b.at)).map(({ file, line }) => ({ file, line })),
}));

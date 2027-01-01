// What the helpers that ask the language service of TypeScript share: the request on stdin, the compiler, the configurations
// of the project with the files of each, and the name in a declaration.
//
// Each file belongs to the nearest tsconfig.json or jsconfig.json, or to a configuration that one refers to. Every
// configuration is asked, with its own files and those of the map. A non-zero exit means no answer; the reason is on stderr.

import { createRequire } from 'node:module';
import fs from 'node:fs';
import path from 'node:path';

export function fail(message) {
    process.stderr.write(message + '\n');
    process.exit(1);
}

export const request = JSON.parse(fs.readFileSync(0, 'utf8'));
export const root = fs.realpathSync(request.root).replaceAll(path.sep, '/');
export const absolute = (file) => root + '/' + file;
export let ts;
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

/** The files of each configuration, '' for those without one. */
export const groups = new Map();
for (const file of new Set([request.file, ...request.files].map(absolute))) {
    if (fs.existsSync(file)) {
        const nearest = nearestConfiguration(file);
        const config = holder(nearest, file) ?? nearest;
        groups.set(config, [...(groups.get(config) ?? []), file]);
    }
}

/** @param {Map<string, string>} texts instead of what the files hold */
export function service(config, files, texts = new Map()) {
    const { options, fileNames } = config === '' ? { options: { module: ts.ModuleKind.ESNext, moduleResolution: ts.ModuleResolutionKind.Bundler, target: ts.ScriptTarget.Latest }, fileNames: [] } : configuration(config);
    const names = [...new Set([...fileNames, ...files])];

    return ts.createLanguageService({
        ...ts.sys,
        useCaseSensitiveFileNames: () => ts.sys.useCaseSensitiveFileNames,
        getCompilationSettings: () => ({ ...options, allowJs: true, noEmit: true }),
        getScriptFileNames: () => names,
        getScriptVersion: (file) => (texts.has(file) ? '2' : '1'),
        getScriptSnapshot: (file) => {
            const text = texts.get(file) ?? ts.sys.readFile(file);

            return text === undefined ? undefined : ts.ScriptSnapshot.fromString(text);
        },
        getCurrentDirectory: () => (config === '' ? root : path.posix.dirname(config)),
        getDefaultLibFileName: (used) => ts.getDefaultLibFilePath(used),
    }, registry);
}

const registry = ts.createDocumentRegistry();

/** The name in the declaration, which is what the compiler is asked about. */
export function declaredName(source, wanted) {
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

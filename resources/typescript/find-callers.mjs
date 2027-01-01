// Finds every use of one TypeScript/JavaScript declaration for voku/agent-map, with the language service of the compiler.
//
// Protocol: one JSON request on stdin, one JSON response on stdout.
//   request:  {"root": "/abs/project", "file": "src/a.ts", "name": "total" | "Cart::sum", "files": ["src/a.ts", ...], "compiler": "/abs/.../typescript"}
//   response: {"uses": [{"file": "src/b.ts", "line": 7}, ...]}, sorted, without the declaration itself and without imports

import { absolute, declaredName, fail, groups, request, root, service, ts } from './project.mjs';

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

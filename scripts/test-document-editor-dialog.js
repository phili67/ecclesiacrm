const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../src/skin/js/document.js'), 'utf8');
const start = source.indexOf('    const DocumentEditorWindow =');
const end = source.indexOf('\n});', start);
assert.ok(start !== -1 && end !== -1);

let options;
const context = {
    bootbox: { dialog: value => { options = value; return {}; } },
    BootboxContent: () => '',
    i18next: { t: value => value },
    document: {},
    $: () => ({ on() {} })
};
const open = vm.runInNewContext(source.slice(start, end) + '\nDocumentEditorWindow', context);
for (const mode of ['create', 'edit']) {
    open(mode, 1);
    assert.equal(options.scrollable, true);
    assert.equal(options.buttons.length, 2);
}
console.log('Document editor dialog tests passed');

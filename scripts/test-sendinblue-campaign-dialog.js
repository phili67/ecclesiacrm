const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../src/Plugins/SendInBlue/skin/js/Campaign.js'), 'utf8');
const start = source.indexOf('    const createCampaignEditorWindow =');
const end = source.indexOf('\n    const getSendInBlueMergeTags =', start);
assert.ok(start !== -1 && end !== -1);

let options;
const context = {
    bootbox: { dialog: value => { options = value; return {}; } },
    BootboxCampaignContent: () => '',
    i18next: { t: value => value },
    document: {},
    $: () => ({ on() {} })
};
const open = vm.runInNewContext(source.slice(start, end) + '\ncreateCampaignEditorWindow', context);
for (const tag of ['', 'tag']) {
    open(1, tag);
    assert.equal(options.scrollable, true);
    assert.ok(options.buttons.cancel && options.buttons.success);
}
console.log('SendInBlue campaign dialog tests passed');

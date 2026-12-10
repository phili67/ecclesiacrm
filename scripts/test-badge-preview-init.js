const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '../src');
const template = fs.readFileSync(path.join(root, 'v2/templates/group/groupbadge.php'), 'utf8');
const scripts = [...template.matchAll(/skin\/js\/(group\/groupbadge|BadgeSticker)\.js/g)].map(match => match[1]);
assert.equal(scripts.length, 2);

function initialize(scriptNames) {
    const ready = [];
    const requests = [];
    const preview = { src: '' };
    const elements = {
        colorpicker() { return this; },
        on() { return this; },
        val() { return ''; },
        data() { return {}; }
    };
    function $(value) {
        if (typeof value === 'function') {
            ready.push(value);
            return;
        }
        return elements;
    }

    const context = {
        $,
        document: {
            addEventListener() {},
            getElementById() { return preview; }
        },
        window: { CRM: { APIRequest(options, callback) { requests.push({ options, callback }); } } }
    };
    for (const script of scriptNames) {
        vm.runInNewContext(fs.readFileSync(path.join(root, 'skin/js', script + '.js'), 'utf8'), context);
    }
    ready.forEach(callback => callback());
    return { requests, preview };
}

const group = initialize(scripts);
assert.ok(group.requests.length > 0);
assert.ok(group.requests.every(request => request.options.path === 'groups/render/sundayschool/badge'));
group.requests[0].callback({ imgData: 'data:image/jpg;base64,dGVzdA==' });
assert.equal(group.preview.src, 'data:image/jpg;base64,dGVzdA==');

const cart = initialize(['BadgeSticker']);
assert.equal(cart.requests[0].options.path, 'cart/render/badge');

console.log('Badge preview initialization tests passed.');

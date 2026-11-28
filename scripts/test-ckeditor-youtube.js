const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../src/skin/js/ckeditor/ckeditorextension.js'), 'utf8');
const factories = new Map();
const calls = [];
const errors = [];
let prompt;
let configuration;
const command = { isEnabled: true, value: undefined };
let selected = null;
let restoredSelection = null;
let clickListener;
const editor = {
    config: { get: key => key === 'crm.preset' ? 'event' : null },
    commands: { get: () => command },
    model: {
        document: { selection: { getSelectedElement: () => selected } },
        change: callback => callback({ setSelection: (element, place) => {
            restoredSelection = [element, place];
            selected = element;
            command.value = element.getAttribute ? element.getAttribute('url') : command.value;
        } })
    },
    ui: {
        componentFactory: { add: (name, factory) => factories.set(name, factory) },
        view: { editable: { element: { style: {} } }, element: { classList: { toggle() {} } } }
    },
    editing: {
        mapper: { toModelElement: figure => figure.media },
        view: { focus() {}, addObserver() {}, document: {} }
    },
    execute: (...args) => calls.push(args)
};
class Plugin {
    constructor(instance) { this.editor = instance; }
    listenTo(target, name, callback) {
        if (name === 'click') clickListener = callback;
    }
}
class ButtonView {
    extendTemplate() {}
    set() {}
    bind() { return { to: (...args) => { this.binding = args; } }; }
    on(name, callback) { this.callback = callback; }
}
const CK = {
    Plugin,
    ButtonView,
    ClickObserver: class {},
    ClassicEditor: { create: (element, config) => {
        configuration = config;
        const tools = config.plugins.find(plugin => plugin && plugin.pluginName === 'CRMEditorTools');
        new tools(editor).init();
        return Promise.resolve(editor);
    } }
};
const element = { id: 'editor', closest: () => null };
const CRM = { lang: 'en', DisplayNormalAlert: (title, message) => errors.push(message) };
const window = {
    CRM,
    CKEDITOR: CK,
    matchMedia: () => ({ matches: false, addEventListener() {} }),
    bootbox: { prompt: options => { prompt = options; } }
};
const document = {
    getElementById: () => element,
    querySelector: () => ({}),
    baseURI: 'https://crm.example/'
};

async function main() {
    vm.runInNewContext(source, { window, document, URL, console, Map, WeakMap, Promise });
    await CRM.createEditor('editor', { preset: 'event' });
    assert.ok(configuration.toolbar.items.includes('insertYouTube'));
    assert.deepEqual(Array.from(configuration.mediaEmbed.removeProviders), ['youtube']);
    const provider = configuration.mediaEmbed.extraProviders[0];
    assert.equal(configuration.mediaEmbed.previewsInData, true);

    const button = factories.get('insertYouTube')('en');
    assert.equal(button.binding[0], command);
    button.callback();
    assert.equal(prompt.value, '');
    for (const [url, id, start] of [
        ['https://www.youtube.com/watch?v=abc-123&t=42', 'abc-123', '42'],
        ['https://m.youtube.com/v/abc-123', 'abc-123', ''],
        ['https://youtube.com/shorts/abc-123?t=9', 'abc-123', '9'],
        ['https://youtube.com/embed/abc-123?start=5', 'abc-123', '5'],
        ['youtu.be/abc-123?t=3', 'abc-123', '3']
    ]) {
        const count = calls.length;
        prompt.callback(url);
        assert.equal(calls.length, count + 1);
        assert.equal(calls[count][0], 'mediaEmbed');
        const normalized = calls[count][1].replace(/^https?:\/\//, '').replace(/^www\./, '');
        const match = provider.url.map(pattern => normalized.match(pattern)).find(Boolean);
        assert.ok(match);
        const html = provider.html(match);
        assert.ok(html.includes('https://www.youtube-nocookie.com/embed/' + id + (start ? '?start=' + start : '')));
        assert.ok(html.includes('padding-bottom:56.25%'));
    }
    const count = calls.length;
    for (const url of ['', 'https://youtube.com.evil.example/watch?v=abc', 'javascript://youtube.com/watch?v=abc', 'https://youtube.com@evil.example/watch?v=abc']) {
        assert.equal(prompt.callback(url), false);
    }
    prompt.callback(null);
    assert.equal(calls.length, count);
    assert.equal(errors.length, 4);

    const media = { is: (type, name) => type === 'element' && name === 'media' };
    selected = media;
    command.value = 'https://youtu.be/old_video';
    button.callback();
    assert.equal(prompt.value, command.value);
    assert.ok(prompt.buttons.confirm.label.includes('Save'));
    selected = null;
    prompt.callback('https://youtu.be/new_video');
    assert.equal(restoredSelection[0], media);
    assert.equal(restoredSelection[1], 'on');
    assert.equal(calls.at(-1)[1], 'https://youtu.be/new_video');

    const youtube = {
        is: (type, name) => type === 'element' && name === 'media',
        getAttribute: () => 'https://www.youtube.com/watch?v=old_video'
    };
    const figure = { is: (type, name) => type === 'element' && name === 'figure', media: youtube };
    const click = {
        domEvent: { detail: 2 },
        target: { getAncestors: () => [figure] },
        preventDefault() { this.prevented = true; }
    };
    prompt = null;
    clickListener({}, click);
    assert.equal(click.prevented, true);
    assert.equal(prompt.value, youtube.getAttribute('url'));
    assert.equal(restoredSelection[0], youtube);
    prompt.callback(null);
    prompt = null;
    click.domEvent.detail = 1;
    clickListener({}, click);
    assert.equal(prompt, null);
    click.domEvent.detail = 2;
    youtube.getAttribute = () => 'https://vimeo.com/123';
    clickListener({}, click);
    assert.equal(prompt, null);
    editor.isReadOnly = true;
    youtube.getAttribute = () => 'https://youtu.be/old_video';
    clickListener({}, click);
    assert.equal(prompt, null);
    console.log('CKEditor YouTube tests passed');
}

main().catch(error => { console.error(error); process.exitCode = 1; });

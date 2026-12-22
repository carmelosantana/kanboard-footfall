import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createContext, runInContext } from 'node:vm';

const code = readFileSync(new URL('../../Assets/js/footfall-recorder.js', import.meta.url), 'utf8');
function wrap() {
    const window = {};
    const seen = [];
    let options;
    window.rrwebRecord = { record(opts) { options = opts; return () => 'stopped'; } };
    runInContext(code, createContext({ window }));
    const stop = window.footfallRecord({ maskAllInputs: true, emit: (event) => seen.push(event) });
    return { emit: (event) => options.emit(event), options, seen, stop };
}
const plain = (value) => JSON.parse(JSON.stringify(value));

test('a recording leaves the browser without query strings, attributes, comments or text', () => {
    const r = wrap();
    assert.equal(r.options.maskAllInputs, true);
    r.emit({ type: 4, timestamp: 1, data: { href: 'https://example.com/account?email=alice%40example.com#access_token=SECRET', width: 1, height: 2 } });
    r.emit({ type: 2, timestamp: 2, data: { initialOffset: { top: 0, left: 0 }, node: { type: 0, id: 1, compatMode: 'CSS1Compat', childNodes: [
        { type: 1, id: 9, name: 'html', publicId: '', systemId: '' },
        { type: 2, id: 2, tagName: 'a', attributes: { id: 'user-1234567', class: 'btn on', href: '/u?t=SECRET', title: 'SECRET', 'aria-label': 'SECRET', 'data-email': 'SECRET', 'aria-expanded': 'true', onclick: 'SECRET', value: 'SECRET', rr_width: '10px' },
            childNodes: [{ type: 3, id: 3, textContent: 'SECRET x' }, { type: 5, id: 4, textContent: 'SECRET' }] },
        { type: 2, id: 5, tagName: 'style', attributes: { _cssText: 'a{color:#123456;background:url("/i?t=SECRET")}' }, childNodes: [{ type: 3, id: 6, textContent: 'b{color:red}' }] },
    ] } } });
    r.emit({ type: 3, timestamp: 3, data: { source: 0, texts: [{ id: 3, value: 'SECRET' }, { id: 6, value: 'b{color:blue}' }], removes: [{ parentId: 2, id: 4 }],
        attributes: [{ id: 2, attributes: { class: null, href: 'SECRET', style: { background: 'url(SECRET)', color: ['red', 'important'], top: false } } }],
        adds: [{ parentId: 5, nextId: null, node: { type: 3, id: 7, textContent: 'i{top:0}' } }, { parentId: 2, nextId: 3, node: { type: 3, id: 8, textContent: 'SECRET' } }] } });
    r.emit({ type: 3, timestamp: 4, data: { source: 5, id: 2, text: 'SECRET', isChecked: true } });
    r.emit({ type: 3, timestamp: 5, data: { source: 8, id: 5, adds: [{ rule: 'a{background:url(SECRET)}', index: 0 }] } });
    r.emit({ type: 5, timestamp: 6, data: { tag: 'SECRET', payload: 'SECRET' } });
    r.emit({ type: 6, timestamp: 6, data: { plugin: 'SECRET' } });
    r.emit({ type: 3, timestamp: 7, data: { source: 11, payload: ['SECRET'] } });
    r.emit({ type: 3, timestamp: 8, data: { source: 2, type: 2, id: 2, x: 1, y: 2 } });

    const text = JSON.stringify(r.seen);
    assert.ok(!/SECRET|alice|1234567/.test(text), text);
    assert.deepEqual(plain(r.seen.map((e) => e.type)), [4, 2, 3, 3, 3, 3]);
    assert.equal(r.seen[0].data.href, 'https://example.com/account');
    const [doctype, link, style] = plain(r.seen[1].data.node.childNodes);
    assert.equal(doctype.name, 'html');
    assert.deepEqual(link.attributes, { id: 'user-#', class: 'btn on', href: '#', 'aria-expanded': 'true', rr_width: '10px' });
    assert.deepEqual(link.childNodes.map((n) => n.textContent), ['****** *', '']);
    assert.equal(style.attributes._cssText, 'a{color:#123456;background:none}');
    assert.equal(style.childNodes[0].textContent, 'b{color:red}');
    const change = plain(r.seen[2].data);
    assert.deepEqual(change.texts, [{ id: 3, value: '******' }, { id: 6, value: 'b{color:blue}' }], 'Style text stays; page text is masked.');
    assert.deepEqual(change.attributes, [{ id: 2, attributes: { class: null, style: { background: 'none', color: ['red', 'important'], top: false } } }]);
    assert.deepEqual(change.adds.map((a) => a.node.textContent), ['i{top:0}', '******']);
    assert.deepEqual(plain(r.seen[5].data), { source: 2, type: 2, id: 2, x: 1, y: 2 });
});

const CASES = JSON.parse(readFileSync(new URL('../Support/replay-css.json', import.meta.url), 'utf8'));
test('stylesheets keep their layout and lose every text and address', () => {
    for (const [css, clean] of CASES) {
        const r = wrap();
        r.emit({ type: 2, timestamp: 1, data: { node: { type: 0, id: 1, childNodes: [{ type: 2, id: 2, tagName: 'style', attributes: { _cssText: css }, childNodes: [{ type: 3, id: 3, textContent: css }] }] } } });
        r.emit({ type: 3, timestamp: 2, data: { source: 8, id: 2, adds: [{ rule: css, index: 0 }], replaceSync: css } });
        r.emit({ type: 3, timestamp: 3, data: { source: 15, id: 1, styles: [{ styleId: 1, rules: [{ rule: css, index: 0 }] }], styleIds: [1] } });
        r.emit({ type: 3, timestamp: 4, data: { source: 0, texts: [{ id: 3, value: css }] } });
        const [full, rule, adopted, text] = plain(r.seen.map((e) => e.data));
        const style = full.node.childNodes[0];
        assert.deepEqual([style.attributes._cssText, style.childNodes[0].textContent, rule.adds[0].rule, rule.replaceSync, adopted.styles[0].rules[0].rule, text.texts[0].value], Array(6).fill(clean), css);
    }
    const r = wrap();
    r.emit({ type: 3, timestamp: 1, data: { source: 13, id: 2, index: [0], set: { property: '--user', value: 'Alice SECRET' } } });
    r.emit({ type: 3, timestamp: 1, data: { source: 13, id: 2, index: [0], set: { property: 'color', value: 'red', priority: 'important' } } });
    r.emit({ type: 3, timestamp: 1, data: { source: 0, attributes: [{ id: 2, attributes: { style: { '--user': ['Alice SECRET', ''], '--c': 'red', content: '"SECRET"', color: ['red', 'important'], top: false } } }] } });
    const [custom, normal, inline] = plain(r.seen.map((e) => e.data));
    assert.deepEqual(custom.set, { property: '--user', value: '' });
    assert.deepEqual(normal.set, { property: 'color', value: 'red', priority: 'important' });
    assert.deepEqual(inline.attributes[0].attributes.style, { '--user': ['', ''], '--c': 'red', content: '""', color: ['red', 'important'], top: false });
});

test('an event it cannot read is dropped, not sent as it is', () => {
    const r = wrap();
    r.emit({ type: 2, timestamp: 1, data: { get node() { throw new Error('x'); } } });
    r.emit(null);
    r.emit({ type: 99, timestamp: 1, data: 'SECRET' });
    assert.deepEqual(r.seen, []);
});

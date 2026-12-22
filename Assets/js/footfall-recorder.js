/*
 * Footfall's wrapper around rrweb's recorder, loaded with it after consent. Masking in rrweb covers text and inputs
 * only, so every event is rebuilt here from an allowlist before anything is queued: no query strings or fragments, no
 * comments, no attribute that can hold a name, address or link. Model/ReplayScrub.php repeats this on playback.
 */
(() => {
    'use strict';

    const ATTRIBUTES = /^(?:id|class|style|type|media|width|height|colspan|rowspan|dir|disabled|checked|selected|hidden|open|role|_cssText|rr_(?:width|height|left|top|scrollLeft|scrollTop))$/;
    const STATES = /^(?:aria-(?:expanded|hidden|selected|checked|current|pressed|disabled)|data-(?:state|theme|open))$/;
    const NUMERIC = new Set([1, 2, 3, 4, 6, 12, 14]);
    const STYLES = new Set([8, 13, 15]);

    const isObject = (value) => value !== null && typeof value === 'object';
    const mask = (text) => (typeof text === 'string' ? text.replace(/\S/gu, '*') : '');
    const plain = (text) => text.replace(/[^\s@]{1,64}@[^\s@]+/g, '').replace(/\d{5,}/g, '#');
    const TOKEN = /\/\*[\s\S]*?(?:\*\/|$)|url\(\s*(?:"(?:\\[\s\S]|[^"\\\n])*"|'(?:\\[\s\S]|[^'\\\n])*'|(?:\\[\s\S]|[^)"'\\])[^)]*)?\s*(?:\)|$)|"(?:\\[\s\S]|[^"\\\n])*(?:"|$|(?=\n))|'(?:\\[\s\S]|[^'\\\n])*(?:'|$|(?=\n))/gi;
    const KEPT_ATTRIBUTE = /\[\s*(?:id|class|type|dir|role|media|aria-(?:expanded|hidden|selected|checked|current|pressed|disabled)|data-(?:state|theme|open))\s*[~|^$*]?=\s*$/i;
    // Words a custom property may hold: anything else could be page data, which looks the same as a font name.
    const WORDS = new Set((
        'inherit initial unset revert none auto normal transparent currentcolor black white red green blue ' +
        'gray grey yellow orange purple pink brown silver navy teal solid dashed dotted double hidden visible ' +
        'scroll inset outset block inline flex grid contents row column wrap nowrap start end center left ' +
        'right top bottom stretch baseline between space-between space-around bold bolder lighter italic ' +
        'uppercase lowercase capitalize underline ease ease-in ease-out ease-in-out linear forwards both ' +
        'infinite alternate all opacity transform color background-color min-content max-content fit-content ' +
        'minmax repeat cover contain no-repeat srgb display-p3 in to from at circle ellipse deg var calc min ' +
        'max clamp env rgb rgba hsl hsla hwb lab lch oklab oklch color-mix linear-gradient radial-gradient ' +
        'conic-gradient cubic-bezier steps translate translatex translatey scale rotate skew blur brightness ' +
        'drop-shadow serif sans-serif monospace system-ui ui-monospace ui-sans-serif light dark'
    ).split(' '));

    /** Whether a custom property's value is only numbers, colours, var() names and the words above. */
    function harmless(value) {
        const rest = value.replace(/#[0-9a-f]{3,8}\b/gi, ' ').replace(/--[\w-]+/g, ' ');
        return !/\d{7}/.test(rest) && (rest.replace(/(?:\d*\.)?\d+(?:%|[a-z]{1,5}\b)?/gi, ' ').match(/[^\s()+*\/%,.!-][^\s()+*\/%,.!]*/g) || [])
            .every((word) => WORDS.has(word.toLowerCase()));
    }

    /**
     * A stylesheet, rule or value with its layout and without what it could say or link to: strings, addresses,
     * comments (but rrweb's own marker), imports, fonts, custom properties that hold words, long numbers in names.
     */
    function css(text) {
        if (typeof text !== 'string') {
            return '';
        }
        return text
            // Escaped letters spell the same name, so url( cannot hide behind them.
            .replace(/\\(?:([0-9a-f]{1,6})\s?|([\s\S]))/gi, (all, hex, char) => {
                const plainChar = hex ? String.fromCharCode(parseInt(hex, 16) & 0xffff) : char;
                return /[a-z-]/i.test(plainChar) ? plainChar : all;
            })
            .replace(TOKEN, (token, at, whole) => {
                if (token.startsWith('/*')) {
                    return token === '/* rr_split */' ? token : '';
                }
                if (/^url/i.test(token)) {
                    return 'none';
                }
                return /^(["'])[\w -]{0,40}\1$/.test(token) && !/\d{5}/.test(token) && KEPT_ATTRIBUTE.test(whole.slice(Math.max(0, at - 60), at)) ? token : '""';
            })
            .replace(/@import[^;]*;?/gi, '')
            .replace(/@font-face\s*\{[^}]*\}?/gi, '')
            .replace(/\[\s*([\w-]+)\s*([~|^$*]?=)\s*([^\]"'\s][^\]"']*)/g, (all, name, op, value) => (
                KEPT_ATTRIBUTE.test('[' + name + op) && /^[\w -]{0,40}$/.test(value) && !/\d{5}/.test(value) ? all : '[' + name + op + '""'))
            .replace(/(^|[;{}\s])(--[\w-]+)(\s*:\s*)(\{[^{}]*\}|[^;{}]*)/g, (all, before, name, colon, value) => (harmless(value) ? all : before))
            .replace(/[\w.+-]{1,64}\\?@[\w-]+(?:\\?\.[\w-]+)+/g, '')
            .replace(/(\.|#(?![0-9a-f]{3,8}\b))([a-z_-][\w-]{0,100}?)\d{5,}/gi, '$1$2');
    }

    /** The value of one property, in an inline style object or a style declaration event. */
    function declared(property, value) {
        if (Array.isArray(value)) {
            return value.map((item) => declared(property, item));
        }
        if (typeof value !== 'string') {
            return isObject(value) ? null : value;
        }
        return property.startsWith('--') && !harmless(value) ? '' : css(value);
    }
    const declarations = (style) => (isObject(style) && !Array.isArray(style)
        ? Object.fromEntries(Object.entries(style).map(([property, value]) => [property, declared(property, value)])) : strings(style, css));

    /** Applies fn to every string; keeps the shape. */
    function strings(value, fn) {
        if (typeof value === 'string') {
            return fn(value);
        }
        if (Array.isArray(value)) {
            return value.map((item) => strings(item, fn));
        }
        return isObject(value) ? Object.fromEntries(Object.entries(value).map(([key, item]) => [key, strings(item, fn)])) : value;
    }

    /** Numbers, booleans and nulls, with the lists and objects that hold them; no text. */
    function numbers(value) {
        if (Array.isArray(value)) {
            return value.filter((item) => typeof item !== 'string').map((item) => (isObject(item) ? numbers(item) : item));
        }
        const out = {};
        for (const [key, item] of Object.entries(value)) {
            if (isObject(item)) {
                out[key] = numbers(item);
            } else if (typeof item !== 'string' && item !== undefined) {
                out[key] = item;
            }
        }
        return out;
    }

    function attributes(all, tag) {
        const out = {};
        for (const [name, value] of Object.entries(all || {})) {
            if (name === 'href' && (tag === 'a' || tag === 'area')) {
                out.href = '#';
            } else if (STATES.test(name)) {
                if (typeof value !== 'string' || /^[a-z-]{0,20}$/i.test(value)) {
                    out[name] = isObject(value) ? null : value;
                }
            } else if (ATTRIBUTES.test(name)) {
                out[name] = name === 'style' ? declarations(value) : name === '_cssText' ? strings(value, css)
                    : typeof value === 'string' ? plain(value) : isObject(value) ? null : value;
            }
        }
        return out;
    }

    function cleaner() {
        const styleElements = new Set();
        const styleText = new Set();

        function node(from, inStyle) {
            const { childNodes, attributes: attrs, ...rest } = from;
            const out = numbers(rest);
            if (from.type === 2) {
                const tag = String(from.tagName);
                inStyle = tag.toLowerCase() === 'style';
                if (inStyle) {
                    styleElements.add(from.id);
                }
                out.tagName = tag;
                out.attributes = attributes(attrs, tag.toLowerCase());
            } else if (from.type === 3) {
                if (inStyle) {
                    styleText.add(from.id);
                }
                out.textContent = inStyle ? css(from.textContent) : mask(from.textContent);
            } else if (from.type === 4 || from.type === 5) {
                out.textContent = '';
            } else {
                for (const key of ['name', 'publicId', 'systemId', 'compatMode']) {
                    if (typeof from[key] === 'string') {
                        out[key] = from[key];
                    }
                }
            }
            if (Array.isArray(childNodes)) {
                out.childNodes = childNodes.map((child) => node(child, inStyle));
            }
            return out;
        }

        function change(data) {
            if (NUMERIC.has(data.source)) {
                return numbers(data);
            }
            if (STYLES.has(data.source)) {
                const { set, ...rest } = data;
                return { ...strings(rest, css), ...(isObject(set) ? { set: { ...set, value: declared(String(set.property), set.value) } } : {}) };
            }
            if (data.source === 5) {
                return { ...numbers(data), text: mask(data.text) };
            }
            if (data.source !== 0) {
                return null;
            }
            const { texts, attributes: changed, removes, adds, ...rest } = data;
            return {
                ...numbers(rest),
                texts: (texts || []).map((t) => ({ ...numbers(t), value: styleText.has(t.id) ? css(t.value) : mask(t.value) })),
                attributes: (changed || []).map(({ attributes: attrs, ...a }) => ({ ...numbers(a), attributes: attributes(attrs, '') })),
                removes: (removes || []).map(numbers),
                adds: (adds || []).map(({ node: added, ...a }) => ({ ...numbers(a), node: node(added, styleElements.has(a.parentId)) })),
            };
        }

        /** The event to send, or null for a kind the player does not need. */
        return (event) => {
            const data = event.data || {};
            let clean = null;
            if (event.type === 4) {
                clean = { ...numbers(data), ...(typeof data.href === 'string' ? { href: data.href.replace(/[?#].*$/s, '') } : {}) };
            } else if (event.type === 2) {
                const { node: root, ...rest } = data;
                clean = { ...numbers(rest), node: node(root, false) };
            } else if (event.type === 3) {
                clean = change(data);
            } else if (event.type === 0 || event.type === 1) {
                clean = {};
            }
            return clean && { type: event.type, timestamp: event.timestamp, data: clean };
        };
    }

    window.footfallRecord = (options) => {
        const record = window.rrwebRecord?.record;
        if (typeof record !== 'function') {
            return null;
        }
        const clean = cleaner();
        return record({
            ...options,
            emit(event) {
                let out = null;
                try {
                    out = clean(event);
                } catch {
                    // What cannot be cleaned is not sent.
                }
                if (out) {
                    options.emit(out);
                }
            },
        });
    };
})();

/*
 * Dark theme helper for pages that set their own light colours (theme-dark.css covers the shared parts).
 * When the dark theme is on, it looks at what is still drawn light – white boxes, near-black text, light borders,
 * soft colour tints – and swaps in the matching dark colour, keeping the hue (a light green tint becomes a dark
 * green one). Pictures, videos, charts and anything inside [data-no-dark] are left alone. Switching back to Light
 * puts every changed colour back. Loaded by includes/theme_head.php.
 */
(function () {
    'use strict';
    var root = document.documentElement, changed = [], obs = null, timer = null;
    var SKIP = { IMG: 1, SVG: 1, CANVAS: 1, VIDEO: 1, IFRAME: 1, PICTURE: 1, SCRIPT: 1, STYLE: 1, LINK: 1, META: 1, OPTION: 1, BR: 1 };

    function parse(c) {
        var m = /rgba?\(\s*([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)(?:[,\s/]+([\d.]+))?/.exec(c || '');
        if (!m) return null;
        return { r: +m[1] / 255, g: +m[2] / 255, b: +m[3] / 255, a: m[4] === undefined ? 1 : +m[4] };
    }
    function hsl(c) {
        var max = Math.max(c.r, c.g, c.b), min = Math.min(c.r, c.g, c.b), l = (max + min) / 2, h = 0, s = 0, d = max - min;
        if (d) {
            s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
            h = max === c.r ? (c.g - c.b) / d + (c.g < c.b ? 6 : 0) : max === c.g ? (c.b - c.r) / d + 2 : (c.r - c.g) / d + 4;
            h *= 60;
        }
        return { h: h, s: s, l: l };
    }
    // the colour actually behind an element (nearest ancestor with a background)
    function bgOf(el) {
        for (var n = el, i = 0; n && n !== document.documentElement && i < 12; n = n.parentElement, i++) {
            var c = parse(getComputedStyle(n).backgroundColor);
            if (c && c.a > 0.4) return hsl(c);
        }
        return null;
    }
    function set(el, prop, val) {
        changed.push([el, prop, el.style.getPropertyValue(prop), el.style.getPropertyPriority(prop)]);
        el.style.setProperty(prop, val, 'important');
    }
    function fix(el) {
        if (SKIP[el.tagName] || el.closest('[data-no-dark]') || el.ownerSVGElement) return;
        var cs = getComputedStyle(el), c, x;
        // background
        c = parse(cs.backgroundColor);
        if (c && c.a > 0.4 && cs.backgroundImage === 'none') {
            x = hsl(c);
            if (x.l >= 0.965) set(el, 'background-color', 'var(--dk-surface)');
            else if (x.l >= 0.88 && x.s < 0.3) set(el, 'background-color', 'var(--dk-surface-2)');
            else if (x.l >= 0.82) set(el, 'background-color', 'hsl(' + Math.round(x.h) + ',' + Math.round(Math.min(x.s, 0.5) * 100) + '%,16%)');
        }
        // text
        c = parse(cs.color);
        var behind = c ? bgOf(el) : null;
        if (c && !(behind && behind.l > 0.32)) {          // text on a coloured button / badge keeps its colour
            x = hsl(c);
            if (x.l < 0.4) set(el, 'color', x.s < 0.2 ? 'var(--dk-text)' : 'hsl(' + Math.round(x.h) + ',' + Math.round(Math.min(x.s, 0.7) * 100) + '%,72%)');
            else if (x.l < 0.62 && x.s < 0.18) set(el, 'color', 'var(--dk-sub)');
        }
        // borders that are drawn
        if (parseFloat(cs.borderTopWidth) || parseFloat(cs.borderBottomWidth) || parseFloat(cs.borderLeftWidth) || parseFloat(cs.borderRightWidth)) {
            c = parse(cs.borderTopColor) || parse(cs.borderBottomColor);
            if (c && c.a > 0.3) { x = hsl(c); if (x.l > 0.78 && x.s < 0.45) set(el, 'border-color', 'var(--dk-line)'); }
        }
    }
    function walk(node) {
        if (!node || node.nodeType !== 1) return;
        fix(node);
        var all = node.getElementsByTagName('*');
        for (var i = 0; i < all.length; i++) fix(all[i]);
    }
    function on() {
        if (root.getAttribute('data-theme') !== 'dark' || !document.body) return;
        walk(document.body);
        if (!obs && window.MutationObserver) {
            var queue = [];
            obs = new MutationObserver(function (list) {
                list.forEach(function (m) { m.addedNodes.forEach(function (n) { if (n.nodeType === 1) queue.push(n); }); });
                clearTimeout(timer);
                timer = setTimeout(function () { var q = queue.splice(0); if (root.getAttribute('data-theme') === 'dark') q.forEach(walk); }, 60);
            });
            obs.observe(document.body, { childList: true, subtree: true });
        }
    }
    function off() {
        if (obs) { obs.disconnect(); obs = null; }
        for (var i = changed.length - 1; i >= 0; i--) {
            var c = changed[i];
            if (c[2]) c[0].style.setProperty(c[1], c[2], c[3]); else c[0].style.removeProperty(c[1]);
        }
        changed = [];
    }
    window.RSSITheme = { refresh: function () { off(); on(); } };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', on); else on();
    // the header's theme button changes data-theme: follow it
    new MutationObserver(function () { off(); on(); }).observe(root, { attributes: true, attributeFilter: ['data-theme'] });
})();

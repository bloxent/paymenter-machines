// The screen of a machine in the page: a small VNC viewer (RFC 6143), written for Bloxent by Zrzur, https://zrzur.com
// It speaks 3.8, signs in with a password, and reads raw, copied and hextile pictures.
(() => {
    // ---- DES, only for the old way VNC checks a password
    const PC1 = [57,49,41,33,25,17,9,1,58,50,42,34,26,18,10,2,59,51,43,35,27,19,11,3,60,52,44,36,63,55,47,39,31,23,15,7,62,54,46,38,30,22,14,6,61,53,45,37,29,21,13,5,28,20,12,4];
    const PC2 = [14,17,11,24,1,5,3,28,15,6,21,10,23,19,12,4,26,8,16,7,27,20,13,2,41,52,31,37,47,55,30,40,51,45,33,48,44,49,39,56,34,53,46,42,50,36,29,32];
    const IP = [58,50,42,34,26,18,10,2,60,52,44,36,28,20,12,4,62,54,46,38,30,22,14,6,64,56,48,40,32,24,16,8,57,49,41,33,25,17,9,1,59,51,43,35,27,19,11,3,61,53,45,37,29,21,13,5,63,55,47,39,31,23,15,7];
    const E = [32,1,2,3,4,5,4,5,6,7,8,9,8,9,10,11,12,13,12,13,14,15,16,17,16,17,18,19,20,21,20,21,22,23,24,25,24,25,26,27,28,29,28,29,30,31,32,1];
    const P = [16,7,20,21,29,12,28,17,1,15,23,26,5,18,31,10,2,8,24,14,32,27,3,9,19,13,30,6,22,11,4,25];
    const S = [
        'e4d12fb83a6c59070f74e2d1a6cb953841e8d62bfc973a50fc8249175b3ea06d', 'f18e6b34972dc05a3d47f28ec01a69b50e7ba4d158c6932fd8a13f42b67c05e9',
        'a09e63f51dc7b428d709346a285ecbf1d6498f30b12c5ae71ad069874fe3b52c', '7de3069a1285bc4fd8b56f03472c1ae9a690cb7df13e52843f06a1d8945bc72e',
        '2c417ab6853fd0e9eb2c47d150fa3986421bad78f9c5630eb8c71e2d6f09a453', 'c1af92680d34e75baf427c9561de0b389ef528c3704a1db6432c95fabe17608d',
        '4b2ef08d3c975a61d0b7491ae35c2f8614bdc37eaf680592 6bd814a7950fe23c', 'd2846fb1a93e50c71fd8a374c56b0e927b419ce206adf3582 1e74a8dfc90356b',
    ].map((row) => [...row.replaceAll(' ', '')].map((c) => parseInt(c, 16)));
    const pick = (bits, by) => by.map((at) => bits[at - 1]);
    const bitsOf = (bytes) => [...bytes].flatMap((b) => [7, 6, 5, 4, 3, 2, 1, 0].map((n) => (b >> n) & 1));
    const bytesOf = (bits) => Uint8Array.from({ length: bits.length / 8 }, (_, i) => bits.slice(i * 8, i * 8 + 8).reduce((sum, bit) => sum * 2 + bit, 0));
    function des(key, block) {
        const keys = []; let k = pick(bitsOf(key), PC1);
        for (const by of [1, 1, 2, 2, 2, 2, 2, 2, 1, 2, 2, 2, 2, 2, 2, 1]) {
            const [c, d] = [k.slice(0, 28), k.slice(28)];
            k = [...c.slice(by), ...c.slice(0, by), ...d.slice(by), ...d.slice(0, by)]; keys.push(pick(k, PC2));
        }
        const start = pick(bitsOf(block), IP); let [l, r] = [start.slice(0, 32), start.slice(32)];
        for (const one of keys) {
            const x = pick(r, E).map((bit, i) => bit ^ one[i]), out = [];
            for (let i = 0; i < 8; i++) {
                const b = x.slice(i * 6, i * 6 + 6), v = S[i][(b[0] * 2 + b[5]) * 16 + b[1] * 8 + b[2] * 4 + b[3] * 2 + b[4]];
                out.push((v >> 3) & 1, (v >> 2) & 1, (v >> 1) & 1, v & 1);
            }
            [l, r] = [r, pick(out, P).map((bit, i) => bit ^ l[i])];
        }
        const last = [...r, ...l], back = []; IP.forEach((from, to) => { back[from - 1] = last[to]; });
        return bytesOf(back);
    }
    // VNC turns the bits of every letter of the password around.
    function answer(word, asked) {
        const key = Uint8Array.from({ length: 8 }, (_, i) => { const c = word.charCodeAt(i) || 0; return [0, 1, 2, 3, 4, 5, 6, 7].reduce((sum, n) => sum | (((c >> n) & 1) << (7 - n)), 0); });
        return Uint8Array.from([...des(key, asked.subarray(0, 8)), ...des(key, asked.subarray(8, 16))]);
    }

    // ---- What a key is called there
    const KEYS = { Backspace: 0xff08, Tab: 0xff09, Enter: 0xff0d, Escape: 0xff1b, Delete: 0xffff, Home: 0xff50, ArrowLeft: 0xff51, ArrowUp: 0xff52, ArrowRight: 0xff53, ArrowDown: 0xff54, PageUp: 0xff55, PageDown: 0xff56, End: 0xff57, Insert: 0xff63, Pause: 0xff13, ScrollLock: 0xff14, PrintScreen: 0xff61, ContextMenu: 0xff67, NumLock: 0xff7f, CapsLock: 0xffe5, AltGraph: 0xfe03 };
    const SIDES = { Shift: [0xffe1, 0xffe2], Control: [0xffe3, 0xffe4], Alt: [0xffe9, 0xffea], Meta: [0xffeb, 0xffec] };
    function symbol(e) {
        if (SIDES[e.key]) return SIDES[e.key][e.location === 2 ? 1 : 0];
        if (KEYS[e.key]) return KEYS[e.key];
        const f = /^F(\d\d?)$/.exec(e.key); if (f) return 0xffbd + Number(f[1]);
        return [...e.key].length === 1 ? letter(e.key) : 0;
    }
    const letter = (c) => { const at = c.codePointAt(0); return at === 10 ? 0xff0d : at === 9 ? 0xff09 : at < 256 ? at : 0x01000000 + at; };

    /** link: { send(bytes), close() }. Whoever makes it calls hear(bytes) and over(). */
    class Screen {
        constructor(canvas, word, said) { Object.assign(this, { canvas, word, said, got: [], size: 0, wait: null, on: false, done: false }); this.at = canvas.getContext('2d', { alpha: false }); }
        hear(bytes) { this.got.push(bytes); this.size += bytes.length; this.wait && this.size >= this.wait[0] && this.give(); }
        give() { const [n, done] = this.wait; this.wait = null; done(this.cut(n)); }
        cut(n) {
            if (this.got[0]?.length >= n) { const one = this.got[0], out = one.subarray(0, n); n === one.length ? this.got.shift() : (this.got[0] = one.subarray(n)); this.size -= n; return out; }
            const out = new Uint8Array(n); let at = 0;
            while (at < n) { const one = this.got[0], part = one.subarray(0, n - at); out.set(part, at); at += part.length; part.length === one.length ? this.got.shift() : (this.got[0] = one.subarray(part.length)); }
            this.size -= n; return out;
        }
        need(n) { if (n === 0) return new Uint8Array(0); if (this.size >= n) return this.cut(n); return new Promise((yes, no) => { this.wait = [n, yes, no]; }); }
        async number(bytes) { return (await this.need(bytes)).reduce((sum, b) => sum * 256 + b, 0); }
        over(why = '') { if (this.done) return; this.done = true; this.on = false; this.wait?.[2]?.(new Error('over')); this.said(why || 'over'); }
        send(...bytes) { this.done || this.link.send(Uint8Array.from(bytes)); }
        async start(link) {
            this.link = link;
            try { await this.hello(); this.on = true; this.said('on'); while (!this.done) await this.next(); } catch (e) { this.over(e.message === 'word' ? 'word' : 'over'); link.close(); }
        }
        async hello() {
            const new38 = String.fromCharCode(...await this.need(12)).slice(4, 11) >= '003.007';
            this.send(...[...(new38 ? 'RFB 003.008\n' : 'RFB 003.003\n')].map((c) => c.charCodeAt(0)));
            let kind;
            if (new38) { const all = await this.need(await this.number(1)); kind = [2, 1].find((one) => all.includes(one)); if (!kind) throw new Error('no'); this.send(kind); } else kind = await this.number(4);
            if (kind === 2) this.send(...answer(this.word, (await this.need(16)).slice()));
            if ((new38 || kind === 2) && await this.number(4) !== 0) throw new Error('word');
            this.send(1);
            const head = await this.need(24); this.sized(head[0] * 256 + head[1], head[2] * 256 + head[3]); await this.need(((head[20] << 24) | (head[21] << 16) | (head[22] << 8) | head[23]) >>> 0);
            this.send(0, 0, 0, 0, 32, 24, 0, 1, 0, 255, 0, 255, 0, 255, 0, 8, 16, 0, 0, 0);
            this.send(2, 0, 0, 4, ...[5, 1, 0, -223].flatMap((n) => [(n >> 24) & 255, (n >> 16) & 255, (n >> 8) & 255, n & 255]));
            this.ask(0);
        }
        sized(w, h) { this.w = w; this.h = h; this.canvas.width = w; this.canvas.height = h; this.canvas.style.aspectRatio = `${w} / ${h}`; this.canvas.style.setProperty('--r', w / h); }
        ask(more = 1) { this.send(3, more, 0, 0, 0, 0, this.w >> 8, this.w & 255, this.h >> 8, this.h & 255); }
        async next() {
            const kind = await this.number(1);
            if (kind === 0) {
                await this.need(1); let whole = false;
                for (let n = await this.number(2); n--;) {
                    const b = await this.need(12), u = (i) => b[i] * 256 + b[i + 1], [x, y, w, h] = [u(0), u(2), u(4), u(6)], how = (b[8] << 24) | (b[9] << 16) | (b[10] << 8) | b[11];
                    if (how === 0) this.paint(x, y, w, h, await this.need(w * h * 4));
                    else if (how === 1) { const s = await this.need(4); w && h && this.at.drawImage(this.canvas, s[0] * 256 + s[1], s[2] * 256 + s[3], w, h, x, y, w, h); }
                    else if (how === 5) await this.tiles(x, y, w, h);
                    else if (how === -223) { this.sized(w, h); whole = true; }
                    else throw new Error('no');
                }
                // The next one when the browser is ready for it: a hidden page asks for nothing.
                requestAnimationFrame(() => this.done || this.ask(whole ? 0 : 1));
            } else if (kind === 1) { await this.need(3); await this.need(6 * await this.number(2)); } else if (kind === 3) { await this.need(3); await this.need(await this.number(4)); } else if (kind !== 2) throw new Error('no');
        }
        paint(x, y, w, h, bytes) { if (!w || !h) return; const p = new Uint8ClampedArray(bytes); for (let i = 3; i < p.length; i += 4) p[i] = 255; this.at.putImageData(new ImageData(p, w, h), x, y); }
        async tiles(x0, y0, w0, h0) {
            const css = (b) => `rgb(${b[0]},${b[1]},${b[2]})`; let [back, front] = ['#000', '#fff'];
            for (let y = y0; y < y0 + h0; y += 16) for (let x = x0; x < x0 + w0; x += 16) {
                const w = Math.min(16, x0 + w0 - x), h = Math.min(16, y0 + h0 - y), how = await this.number(1);
                if (how & 1) { this.paint(x, y, w, h, await this.need(w * h * 4)); continue; }
                if (how & 2) back = css(await this.need(4)); if (how & 4) front = css(await this.need(4));
                this.at.fillStyle = back; this.at.fillRect(x, y, w, h);
                if (how & 8) for (let n = await this.number(1); n--;) {
                    this.at.fillStyle = how & 16 ? css(await this.need(4)) : front; const b = await this.need(2);
                    this.at.fillRect(x + (b[0] >> 4), y + (b[0] & 15), (b[1] >> 4) + 1, (b[1] & 15) + 1);
                }
            }
        }
        key(down, sym) { this.on && sym && this.send(4, down ? 1 : 0, 0, 0, (sym >>> 24) & 255, (sym >> 16) & 255, (sym >> 8) & 255, sym & 255); }
        mouse(mask, x, y) { x = Math.max(0, Math.min(this.w - 1, x)); y = Math.max(0, Math.min(this.h - 1, y)); this.on && this.send(5, mask, x >> 8, x & 255, y >> 8, y & 255); }
        type(text) { for (const c of text.replaceAll('\r', '')) { this.key(1, letter(c)); this.key(0, letter(c)); } }
        together(...all) { for (const one of all) this.key(1, one); for (const one of all.reverse()) this.key(0, one); }
    }

    // ---- The two ways: straight from the browser, or through the shop
    function straight(screen, url, kinds = [[], ['binary']]) {
        const line = new WebSocket(url, kinds[0]); let open = false; line.binaryType = 'arraybuffer';
        line.onopen = () => { open = true; screen.start({ send: (b) => line.readyState === 1 && line.send(b), close: () => line.close() }); };
        line.onmessage = (e) => screen.hear(new Uint8Array(e.data));
        line.onclose = () => (open || kinds.length < 2 ? screen.over() : screen.done || straight(screen, url, kinds.slice(1)));
        screen.stop = () => line.close();
    }
    async function through(screen, path, key, token) {
        const stop = new AbortController(), heads = { 'X-CSRF-TOKEN': token, 'Content-Type': 'application/octet-stream' };
        let [queue, at, busy, last, fails] = [[], 0, false, Date.now(), 0];
        const post = async () => {
            if (busy || screen.done || (!queue.length && Date.now() - last < 8000)) return;
            busy = true; const body = new Uint8Array(queue.reduce((n, b) => n + b.length, 0)); let n = 0; for (const b of queue) { body.set(b, n); n += b.length; } queue = []; last = Date.now();
            for (;;) { const ok = await fetch(`${path}/${key}/${at}`, { method: 'POST', headers: heads, body }).then((r) => r.ok || (r.status === 410 && 'gone'), () => false); if (ok === true) { fails = 0; break; } if (ok === 'gone' || ++fails > 5) { screen.over(); break; } await new Promise((r) => setTimeout(r, 300)); }
            at++; busy = false; queue.length && post();
        };
        const clock = setInterval(post, 1000), link = { send: (b) => { queue.push(b); queueMicrotask(post); }, close: () => stop.abort() };
        const bye = () => { removeEventListener('pagehide', bye); fetch(`${path}/${key}/999999999`, { method: 'POST', headers: heads, keepalive: true }).catch(() => 0); };
        addEventListener('pagehide', bye); screen.stop = () => { bye(); link.close(); };
        try {
            const answer = await fetch(`${path}/${key}`, { signal: stop.signal }); if (!answer.ok) { screen.over(answer.status === 503 ? 'full' : 'over'); return; }
            const read = answer.body.getReader(); screen.start(link);
            for (;;) { const { done, value } = await read.read(); if (done) break; screen.hear(value); }
        } catch { /* closed */ } finally { clearInterval(clock); removeEventListener('pagehide', bye); screen.over(); }
    }

    // What belongs to the line is kept out of the page's own data: there it would be wrapped, and no longer the same thing.
    window.bxScreen = (path, token) => { let live = null, held = [], at = 0, mask = 0; return {
        state: 'off', said: '', text: '', typing: false,
        destroy() { this.leave(); },
        async open() {
            this.leave(); this.state = 'wait'; this.said = '';
            const answer = await fetch(path, { method: 'POST', headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json' } }).catch(() => null), way = await answer?.json().catch(() => ({})) ?? {};
            if (!answer?.ok) { this.state = 'off'; this.said = way.said || 'over'; return; }
            const screen = live = new Screen(this.$refs.screen, way.word, (is) => { if (live !== screen) return; this.state = is === 'on' ? 'on' : 'off'; this.said = is === 'on' ? '' : is; is === 'on' ? this.$refs.screen.focus() : (live = null, held = []); });
            way.url ? straight(screen, way.url) : through(screen, path, way.key, token);
        },
        leave() { const was = live; live = null; held = []; if (was) { was.done = true; was.wait?.[2]?.(new Error('over')); was.stop?.(); } this.state = 'off'; },
        key(e, down) {
            if (this.state !== 'on' || e.isComposing) return;
            // Paste goes on as text.
            if (down && (e.ctrlKey || e.metaKey) && e.code === 'KeyV') return;
            const sym = symbol(e); if (!sym) return; e.preventDefault(); e.stopPropagation();
            if (down) { held.some(([code, was]) => code === e.code && was === sym) || held.push([e.code, sym]); live.key(1, sym); return; }
            // What was pressed is let go, also when Shift has made another letter of it in between.
            const all = held.filter(([code]) => code === e.code); held = held.filter(([code]) => code !== e.code); for (const [, was] of all.length ? all : [[0, sym]]) live.key(0, was);
        },
        away() { for (const [, sym] of held) live?.key(0, sym); held = []; },
        paste(e) { if (this.state !== 'on') return; e.preventDefault(); this.away(); live.type((e.clipboardData?.getData('text') ?? '').slice(0, 4000)); },
        mouse(e, how) {
            if (this.state !== 'on') return; const box = this.$refs.screen.getBoundingClientRect(), x = Math.round((e.clientX - box.left) * live.w / box.width), y = Math.round((e.clientY - box.top) * live.h / box.height), bit = [1, 2, 4][e.button] ?? 0;
            // Not every tiny move: forty in a second are enough for an eye.
            if (how === 'move') { const now = performance.now(); if (now - at < 25) return; at = now; }
            if (how === 'down') { this.$refs.screen.focus(); this.$refs.screen.setPointerCapture?.(e.pointerId); mask |= bit; } else if (how === 'up') mask &= ~bit;
            else if (how === 'wheel') { e.preventDefault(); live.mouse(mask | (e.deltaY < 0 ? 8 : 16), x, y); }
            live.mouse(mask, x, y);
        },
        cad() { live?.together(0xffe3, 0xffe9, 0xffff); this.$refs.screen.focus(); },
        write() { live?.type(this.text); this.text = ''; this.typing = false; this.$refs.screen.focus(); },
        full() { this.$refs.frame.requestFullscreen?.(); this.$refs.screen.focus(); },
    }; };
    window.bxScreenTest = { des, Screen, straight };
})();

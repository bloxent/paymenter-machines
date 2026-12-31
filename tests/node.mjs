// node.mjs: a pretend Proxmox node with one machine and its screen, after the published descriptions (RFB 3.8, RFC 6143 and 6455). Used by screen.mjs.
import { createServer } from 'node:https'; import { createServer as plain } from 'node:http'; import { createCipheriv, createHash, randomBytes } from 'node:crypto';
const [W, H, CW, CH] = [720, 400, 9, 16];
/** more(path, method, body) answers what is not known here. open: a line without encryption and token, as a cloud gives it to the browser itself. */
export function node({ key, cert, atlas, first, id = 4711, more, open }) {
    const it = { mark: '', log: [], keys: [], mice: [], lines: 0, token: 'PVEAPIToken=shop@pve!t=made-up', ticket: '', fb: null, w: W, h: H, col: 0, row: 0, word: null, used: new Set() };
    const mirror = (b) => { let r = 0; for (let n = 0; n < 8; n++) if (b >> n & 1) r |= 128 >> n; return r; };
    const put = (c, x, y, ink = [200, 200, 200]) => { const at = (c.charCodeAt(0) - 32) * CW * CH; for (let j = 0; j < CH; j++) for (let i = 0; i < CW; i++) { const a = atlas[at + j * CW + i] > 110 ? 1 : 0, p = ((y + j) * it.w + x + i) * 4; for (let n = 0; n < 3; n++) it.fb[p + n] = ink[n] * a; } };
    const clean = (w, h) => { it.w = w; it.h = h; it.fb = Buffer.alloc(w * h * 4); it.row = it.col = 0; for (const l of first) { [...l].forEach((c, i) => put(c, i * CW, it.row * CH, l.startsWith('[') && i > 1 && i < 4 ? [90, 220, 120] : undefined)); it.row++; } it.row--; it.col = first.at(-1).length; };
    const server = (open ? plain : (f) => createServer({ key, cert }, f))((q, r) => {
        const path = q.url.split('?')[0].replace('/api2/json', ''); it.log.push(`${q.method} ${path}`); const ok = (data) => { r.setHeader('Content-Type', 'application/json'); r.end(JSON.stringify({ data })); };
        if (q.headers.authorization !== it.token) { r.statusCode = 401; return r.end(); }
        const other = more?.(path, q.method, new URL(q.url, 'https://x').searchParams); if (other !== undefined) return ok(other);
        if (path.endsWith('/config')) return ok({ name: 'play', description: it.mark, scsi0: 'fast:vm-4711-disk-0,size=80G', boot: 'order=scsi0' });
        if (path.endsWith('/status/current')) return ok({ status: 'running', cpu: 0.041, mem: 1.1 * 2 ** 30, maxmem: 4 * 2 ** 30, uptime: 90000 });
        if (path.endsWith('/vncproxy')) { it.ticket = `PVEVNC:${randomBytes(4).toString('hex').toUpperCase()}::${randomBytes(30).toString('base64')}`; return ok({ ticket: it.ticket, port: 5901, user: 'shop@pve!t' }); }
        if (path === '/cluster/resources') return ok([{ vmid: id, type: 'qemu', node: 'a', name: 'play' }]);
        r.statusCode = 501; r.end();
    });
    server.on('upgrade', (q, line) => {
        const u = new URL(q.url, 'https://x'); it.lines++; line.on('error', () => 0); line.on('close', () => it.lines--);
        if (open ? q.headers['sec-websocket-protocol'] !== 'binary' : q.headers.authorization !== it.token || u.searchParams.get('vncticket') !== it.ticket || u.searchParams.get('port') !== '5901' || !u.pathname.endsWith(`/nodes/a/qemu/${id}/vncwebsocket`)) { it.log.push('refused'); return line.end('HTTP/1.1 401 No\r\n\r\n'); }
        line.write(`HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Protocol: binary\r\nSec-WebSocket-Accept: ${createHash('sha1').update(q.headers['sec-websocket-key'] + '258EAFA5-E914-47DA-95CA-C5AB0DC85B11').digest('base64')}\r\n\r\n`);
        const frame = (kind, b) => { const n = b.length, h = n < 126 ? Buffer.from([128 | kind, n]) : n < 65536 ? Buffer.from([128 | kind, 126, n >> 8, n & 255]) : (() => { const x = Buffer.alloc(10); x[0] = 128 | kind; x[1] = 127; x.writeBigUInt64BE(BigInt(n), 2); return x; })(); line.write(h); line.write(b); };
        // Pieces of every size: a picture never arrives as one there either.
        const send = (b) => { for (let at = 0; at < b.length;) { const n = Math.random() < 0.3 ? 1 + Math.floor(Math.random() * 200) : 90000; frame(2, b.subarray(at, at + n)); at += n; } };
        const ping = setInterval(() => frame(9, Buffer.from('hi')), 3000); line.on('close', () => clearInterval(ping));
        let raw = Buffer.alloc(0), got = Buffer.alloc(0), step = 0, asked = 0, dirty = [], order = [0, 1, 2]; const dare = randomBytes(16); it.kick = () => line.destroy();
        const rect = (x, y, w, h, how, body) => { const b = Buffer.alloc(12); [x, y, w, h].forEach((v, i) => b.writeUInt16BE(v, i * 2)); b.writeInt32BE(how, 8); return Buffer.concat([b, body]); };
        const pixels = (x, y, w, h) => { const b = Buffer.alloc(w * h * 4); for (let j = 0; j < h; j++) for (let i = 0; i < w; i++) { const p = ((y + j) * it.w + x + i) * 4, o = (j * w + i) * 4; for (let n = 0; n < 3; n++) b[o + order[n]] = it.fb[p + n]; } return b; };
        const tiles = (x0, y0, w0, h0) => { const out = []; let was = null; for (let y = y0; y < y0 + h0; y += 16) for (let x = x0; x < x0 + w0; x += 16) {
            const w = Math.min(16, x0 + w0 - x), h = Math.min(16, y0 + h0 - y), b = pixels(x, y, w, h), at = (i) => b.readUInt32LE(i * 4), n = new Map(); for (let i = 0; i < w * h; i++) n.set(at(i), (n.get(at(i)) ?? 0) + 1);
            const sorted = [...n].sort((a, z) => z[1] - a[1]).map(([c]) => c), four = (c) => { const f = Buffer.alloc(4); f.writeUInt32LE(c); return f; }; if (sorted.length === 1) { out.push(was === sorted[0] ? Buffer.from([0]) : Buffer.concat([Buffer.from([2]), four(sorted[0])])); was = sorted[0]; continue; }
            const runs = []; for (let j = 0; j < h; j++) for (let i = 0; i < w; i++) { const c = at(j * w + i); if (c === sorted[0]) continue; let e = i; while (e + 1 < w && at(j * w + e + 1) === c) e++; runs.push([c, i, j, e - i]); i = e; }
            if (runs.length > 120) { out.push(Buffer.from([1]), b); was = null; continue; }
            const many = sorted.length > 2; out.push(Buffer.from([2 | 8 | (many ? 16 : 4)]), four(sorted[0]), ...(many ? [] : [four(sorted[1])]), Buffer.from([runs.length]), ...runs.flatMap(([c, i, j, l]) => [...(many ? [four(c)] : []), Buffer.from([i << 4 | j, l << 4])])); was = sorted[0];
        } return Buffer.concat(out); };
        const answer = () => { if (!asked || !dirty.length) return; const all = dirty.splice(0).map((d) => d()); asked = 0; send(Buffer.concat([Buffer.from([0, 0, all.length >> 8, all.length & 255]), ...all])); };
        it.bell = () => send(Buffer.from([2])); it.clip = (t) => { const b = Buffer.alloc(8); b[0] = 3; b.writeUInt32BE(t.length, 4); send(Buffer.concat([b, Buffer.from(t)])); };
        it.size = (w, h) => { clean(w, h); dirty = [() => rect(0, 0, w, h, -223, Buffer.alloc(0))]; answer(); };
        const type = (s) => {
            const c = s === 0xff0d ? '\n' : s >= 32 && s < 127 ? String.fromCharCode(s) : ''; if (!c) return;
            if (c === '\n' || it.col >= Math.floor(it.w / CW)) { it.col = 0; it.row++; if ((it.row + 1) * CH > it.h) { it.row--; it.fb.copy(it.fb, 0, CH * it.w * 4); it.fb.fill(0, (it.h - CH) * it.w * 4); const [w, h] = [it.w, it.h]; dirty.push(() => rect(0, 0, w, h - CH, 1, Buffer.from([0, 0, 0, CH])), () => rect(0, h - CH, w, CH, 0, pixels(0, h - CH, w, CH))); } }
            if (c !== '\n') { const [x, y] = [it.col * CW, it.row * CH]; put(c, x, y); it.col++; dirty.push(() => rect(x, y, CW, CH, 0, pixels(x, y, CW, CH))); }
        };
        const hear = () => { for (;;) {
            const take = (n) => { if (got.length < n) return null; const b = got.subarray(0, n); got = got.subarray(n); return b; }; let b;
            if (step === 0) { if (!(b = take(12))) return; it.log.push(b.toString().trim()); step++; send(Buffer.from([2, 2, 16])); } else if (step === 1) { if (!(b = take(1))) return; step++; send(dare); }
            else if (step === 2) { if (!(b = take(16))) return; const k = Buffer.alloc(8); Buffer.from(it.ticket.slice(0, 8)).forEach((v, i) => { k[i] = mirror(v); }); const c = createCipheriv('des-ede3-ecb', Buffer.concat([k, k, k]), null).setAutoPadding(false), good = Buffer.concat([c.update(dare), c.final()]).equals(b); it.word = good; send(Buffer.from([0, 0, 0, good ? 0 : 1])); if (!good) { return line.end(); } step++; }
            else if (step === 3) { if (!(b = take(1))) return; it.fb ?? clean(W, H); const h = Buffer.alloc(24); h.writeUInt16BE(it.w, 0); h.writeUInt16BE(it.h, 2); Buffer.from([32, 24, 0, 1, 0, 255, 0, 255, 0, 255, 16, 8, 0]).copy(h, 4); h.writeUInt32BE(4, 20); send(Buffer.concat([h, Buffer.from('play')])); step++; }
            else { const n = { 0: 20, 2: 4, 3: 10, 4: 8, 5: 6 }[got[0]]; if (!got.length || got.length < n) return; if (got[0] === 2 && got.length < 4 + got.readUInt16BE(2) * 4) return; b = take(got[0] === 2 ? 4 + got.readUInt16BE(2) * 4 : n); if (!n) { it.log.push('odd'); return line.destroy(); }
                if (b[0] === 0) order = [b[14] / 8, b[15] / 8, b[16] / 8]; if (b[0] === 3) { asked = 1; if (!b[1]) { const [w, h] = [it.w, it.h]; dirty = [() => rect(0, 0, w, h, 5, tiles(0, 0, w, h))]; } answer(); }
                if (b[0] === 4) { const s = b.readUInt32BE(4); it.keys.push([b[1], s]); if (b[1]) { type(s); answer(); } } if (b[0] === 5) it.mice.push([b[1], b.readUInt16BE(2), b.readUInt16BE(4)]); }
        } };
        line.on('data', (d) => { raw = Buffer.concat([raw, d]); for (;;) { if (raw.length < 6) return; let n = raw[1] & 127, at = 2; if (!(raw[1] & 128)) { it.log.push('no mask'); return line.destroy(); } if (n === 126) { n = raw.readUInt16BE(2); at = 4; } else if (n === 127) { n = Number(raw.readBigUInt64BE(2)); at = 10; } if (raw.length < at + 4 + n) return; const k = raw.subarray(at, at + 4), b = Buffer.from(raw.subarray(at + 4, at + 4 + n)); for (let i = 0; i < n; i++) b[i] ^= k[i & 3]; const kind = raw[0] & 15; raw = raw.subarray(at + 4 + n); if (kind === 10) it.pong = true; if (kind === 8) return line.end(); if (kind < 3) { got = Buffer.concat([got, b]); hear(); } } });
        send(Buffer.from('RFB 003.008\n'));
    });
    return new Promise((done) => server.listen(0, '127.0.0.1', () => done(Object.assign(it, { port: server.address().port, close: () => { server.closeAllConnections(); server.close(); } }))));
}

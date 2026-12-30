/**
 * MAX web.max.ru binary frames (protocol 10, since 2026-11-19).
 * Header: ver, cmd, seq i16be, opcode i16be, lz4 factor, length u24be.
 * Body: MessagePack. Integers outside the safe range use ext type 1.
 */
(function (root) {
    'use strict';

    const HEADER = 10;
    const PROTO = 10;
    const MAX_SAFE = 9007199254740991;

    function asBytes(data) {
        if (!data) return null;
        if (data instanceof Uint8Array) return data;
        if (data instanceof ArrayBuffer) return new Uint8Array(data);
        if (ArrayBuffer.isView(data)) return new Uint8Array(data.buffer, data.byteOffset, data.byteLength);
        if (typeof Buffer !== 'undefined' && Buffer.isBuffer && Buffer.isBuffer(data)) {
            return new Uint8Array(data.buffer, data.byteOffset, data.byteLength);
        }
        return null;
    }

    function readU16(bytes, offset) {
        return (bytes[offset] << 8) | bytes[offset + 1];
    }

    function readI16(bytes, offset) {
        const value = readU16(bytes, offset);
        return value > 0x7fff ? value - 0x10000 : value;
    }

    function readU24(bytes, offset) {
        return (bytes[offset] << 16) | (bytes[offset + 1] << 8) | bytes[offset + 2];
    }

    function lz4Decompress(src, maxDest) {
        const dst = new Uint8Array(maxDest);
        let s = 0;
        let d = 0;
        while (s < src.length) {
            const token = src[s++];
            let litLen = token >> 4;
            if (litLen === 15) {
                let extra;
                do {
                    if (s >= src.length) throw new Error('lz4_literals');
                    extra = src[s++];
                    litLen += extra;
                } while (extra === 255);
            }
            if (s + litLen > src.length || d + litLen > dst.length) throw new Error('lz4_copy');
            dst.set(src.subarray(s, s + litLen), d);
            s += litLen;
            d += litLen;
            if (s >= src.length) break;
            if (s + 2 > src.length) throw new Error('lz4_offset');
            const offset = src[s] | (src[s + 1] << 8);
            s += 2;
            if (offset === 0 || offset > d) throw new Error('lz4_match');
            let matchLen = (token & 15) + 4;
            if ((token & 15) === 15) {
                let extra;
                do {
                    if (s >= src.length) throw new Error('lz4_match_len');
                    extra = src[s++];
                    matchLen += extra;
                } while (extra === 255);
            }
            if (d + matchLen > dst.length) throw new Error('lz4_dest');
            let match = d - offset;
            for (let i = 0; i < matchLen; i++) dst[d++] = dst[match++];
        }
        return dst.subarray(0, d);
    }

    function MsgReader(bytes) {
        this.bytes = bytes;
        this.i = 0;
        this.view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
    }

    MsgReader.prototype.need = function (n) {
        if (this.i + n > this.bytes.length) throw new Error('msgpack_short');
    };

    MsgReader.prototype.u8 = function () {
        this.need(1);
        return this.bytes[this.i++];
    };

    MsgReader.prototype.slice = function (n) {
        this.need(n);
        const out = this.bytes.subarray(this.i, this.i + n);
        this.i += n;
        return out;
    };

    function decodeInt64(reader, signed) {
        reader.need(8);
        const hi = reader.view.getUint32(reader.i);
        const lo = reader.view.getUint32(reader.i + 4);
        reader.i += 8;
        if (!signed) {
            if (hi === 0 && lo <= MAX_SAFE) return lo;
            if (hi <= 0x1fffff) {
                const value = hi * 0x100000000 + lo;
                if (value <= MAX_SAFE) return value;
            }
            return (BigInt(hi) << 32n | BigInt(lo)).toString();
        }
        let value = (BigInt(hi) << 32n) | BigInt(lo);
        if (value >= 0x8000000000000000n) value -= 0x10000000000000000n;
        if (value >= BigInt(-MAX_SAFE) && value <= BigInt(MAX_SAFE)) return Number(value);
        return value.toString();
    }

    function decodeValue(reader) {
        const tag = reader.u8();
        if (tag <= 0x7f) return tag;
        if (tag >= 0xe0) return tag - 0x100;
        if ((tag & 0xf0) === 0x80) return decodeMap(reader, tag & 0x0f);
        if ((tag & 0xf0) === 0x90) return decodeArray(reader, tag & 0x0f);
        if ((tag & 0xe0) === 0xa0) return decodeStr(reader, tag & 0x1f);
        switch (tag) {
            case 0xc0: return null;
            case 0xc2: return false;
            case 0xc3: return true;
            case 0xc4: return reader.slice(reader.u8());
            case 0xc5: {
                reader.need(2);
                const n = readU16(reader.bytes, reader.i);
                reader.i += 2;
                return reader.slice(n);
            }
            case 0xc6: {
                reader.need(4);
                const n = reader.view.getUint32(reader.i);
                reader.i += 4;
                return reader.slice(n);
            }
            case 0xc7: return decodeExt(reader, reader.u8());
            case 0xc8: {
                reader.need(2);
                const n = readU16(reader.bytes, reader.i);
                reader.i += 2;
                return decodeExt(reader, n);
            }
            case 0xc9: {
                reader.need(4);
                const n = reader.view.getUint32(reader.i);
                reader.i += 4;
                return decodeExt(reader, n);
            }
            case 0xca: {
                reader.need(4);
                const value = reader.view.getFloat32(reader.i);
                reader.i += 4;
                return value;
            }
            case 0xcb: {
                reader.need(8);
                const value = reader.view.getFloat64(reader.i);
                reader.i += 8;
                return value;
            }
            case 0xcc: return reader.u8();
            case 0xcd: {
                reader.need(2);
                const value = readU16(reader.bytes, reader.i);
                reader.i += 2;
                return value;
            }
            case 0xce: {
                reader.need(4);
                const value = reader.view.getUint32(reader.i);
                reader.i += 4;
                return value;
            }
            case 0xcf: return decodeInt64(reader, false);
            case 0xd0: {
                const value = reader.u8();
                return value > 0x7f ? value - 0x100 : value;
            }
            case 0xd1: {
                const value = readI16(reader.bytes, reader.i);
                reader.need(2);
                reader.i += 2;
                return value;
            }
            case 0xd2: {
                reader.need(4);
                const value = reader.view.getInt32(reader.i);
                reader.i += 4;
                return value;
            }
            case 0xd3: return decodeInt64(reader, true);
            case 0xd4: return decodeExt(reader, 1);
            case 0xd5: return decodeExt(reader, 2);
            case 0xd6: return decodeExt(reader, 4);
            case 0xd7: return decodeExt(reader, 8);
            case 0xd8: return decodeExt(reader, 16);
            case 0xd9: return decodeStr(reader, reader.u8());
            case 0xda: {
                reader.need(2);
                const n = readU16(reader.bytes, reader.i);
                reader.i += 2;
                return decodeStr(reader, n);
            }
            case 0xdb: {
                reader.need(4);
                const n = reader.view.getUint32(reader.i);
                reader.i += 4;
                return decodeStr(reader, n);
            }
            case 0xdc: {
                reader.need(2);
                const n = readU16(reader.bytes, reader.i);
                reader.i += 2;
                return decodeArray(reader, n);
            }
            case 0xdd: {
                reader.need(4);
                const n = reader.view.getUint32(reader.i);
                reader.i += 4;
                return decodeArray(reader, n);
            }
            case 0xde: {
                reader.need(2);
                const n = readU16(reader.bytes, reader.i);
                reader.i += 2;
                return decodeMap(reader, n);
            }
            case 0xdf: {
                reader.need(4);
                const n = reader.view.getUint32(reader.i);
                reader.i += 4;
                return decodeMap(reader, n);
            }
            default:
                throw new Error('msgpack_tag');
        }
    }

    function decodeStr(reader, n) {
        const slice = reader.slice(n);
        if (typeof TextDecoder !== 'undefined') return new TextDecoder().decode(slice);
        return Buffer.from(slice).toString('utf8');
    }

    function decodeArray(reader, n) {
        const out = new Array(n);
        for (let i = 0; i < n; i++) out[i] = decodeValue(reader);
        return out;
    }

    function decodeMap(reader, n) {
        const out = {};
        for (let i = 0; i < n; i++) {
            const key = decodeValue(reader);
            out[String(key)] = decodeValue(reader);
        }
        return out;
    }

    function decodeExt(reader, n) {
        const type = reader.u8();
        const data = reader.slice(n);
        if (type === 1) {
            const inner = new MsgReader(data);
            return decodeValue(inner);
        }
        return { type: type, data: data };
    }

    function unpackMsgpack(bytes) {
        if (!bytes || !bytes.length) return {};
        const reader = new MsgReader(bytes);
        const value = decodeValue(reader);
        if (value === null || value === undefined) return {};
        if (typeof value !== 'object' || Array.isArray(value)) {
            throw new Error('msgpack_map');
        }
        return value;
    }

    function writeU64(n, out) {
        for (let shift = 56n; shift >= 0n; shift -= 8n) out.push(Number((n >> shift) & 0xffn));
    }

    function packNativeInt(n, out) {
        if (n >= 0n) {
            if (n <= 0x7fn) out.push(Number(n));
            else if (n <= 0xffn) out.push(0xcc, Number(n));
            else if (n <= 0xffffn) out.push(0xcd, Number(n >> 8n), Number(n & 0xffn));
            else if (n <= 0xffffffffn) {
                out.push(0xce, Number(n >> 24n), Number((n >> 16n) & 0xffn), Number((n >> 8n) & 0xffn), Number(n & 0xffn));
            } else {
                out.push(0xcf);
                writeU64(n, out);
            }
            return;
        }
        if (n >= -32n) out.push(Number(n) & 0xff);
        else if (n >= -128n) out.push(0xd0, Number(n) & 0xff);
        else if (n >= -32768n) {
            const v = Number(n);
            out.push(0xd1, (v >> 8) & 0xff, v & 0xff);
        } else if (n >= -2147483648n) {
            const v = Number(n);
            out.push(0xd2, (v >> 24) & 0xff, (v >> 16) & 0xff, (v >> 8) & 0xff, v & 0xff);
        } else {
            out.push(0xd3);
            writeU64(n < 0n ? n + 0x10000000000000000n : n, out);
        }
    }

    function packInt(value, out) {
        let n;
        if (typeof value === 'bigint') n = value;
        else if (typeof value === 'string' && /^-?\d+$/.test(value)) n = BigInt(value);
        else n = BigInt(value);
        if (n > 0xffffffffn || n < -0x80000000n) {
            const inner = [];
            packNativeInt(n, inner);
            out.push(0xc7, inner.length, 1);
            for (let i = 0; i < inner.length; i++) out.push(inner[i]);
            return;
        }
        packNativeInt(n, out);
    }

    function packStr(text, out) {
        const bytes = typeof TextEncoder !== 'undefined'
            ? new TextEncoder().encode(text)
            : new Uint8Array(Buffer.from(text, 'utf8'));
        if (bytes.length <= 31) out.push(0xa0 | bytes.length);
        else if (bytes.length <= 0xff) out.push(0xd9, bytes.length);
        else if (bytes.length <= 0xffff) out.push(0xda, bytes.length >> 8, bytes.length & 0xff);
        else out.push(0xdb, (bytes.length >>> 24) & 0xff, (bytes.length >>> 16) & 0xff, (bytes.length >>> 8) & 0xff, bytes.length & 0xff);
        for (let i = 0; i < bytes.length; i++) out.push(bytes[i]);
    }

    function packValue(value, out) {
        if (value === null || value === undefined) {
            out.push(0xc0);
            return;
        }
        if (value === false) {
            out.push(0xc2);
            return;
        }
        if (value === true) {
            out.push(0xc3);
            return;
        }
        if (typeof value === 'bigint' || (typeof value === 'number' && Number.isFinite(value) && Math.floor(value) === value)) {
            packInt(value, out);
            return;
        }
        if (typeof value === 'string') {
            if (/^-?\d+$/.test(value) && (value.length > 15 || !Number.isSafeInteger(Number(value)))) {
                packInt(value, out);
                return;
            }
            packStr(value, out);
            return;
        }
        if (typeof value === 'number') {
            const buf = new ArrayBuffer(8);
            new DataView(buf).setFloat64(0, value);
            out.push(0xcb);
            const bytes = new Uint8Array(buf);
            for (let i = 0; i < 8; i++) out.push(bytes[i]);
            return;
        }
        if (Array.isArray(value)) {
            if (value.length <= 15) out.push(0x90 | value.length);
            else if (value.length <= 0xffff) out.push(0xdc, value.length >> 8, value.length & 0xff);
            else out.push(0xdd, (value.length >>> 24) & 0xff, (value.length >>> 16) & 0xff, (value.length >>> 8) & 0xff, value.length & 0xff);
            for (let i = 0; i < value.length; i++) packValue(value[i], out);
            return;
        }
        if (typeof value === 'object') {
            const keys = Object.keys(value);
            if (keys.length <= 15) out.push(0x80 | keys.length);
            else if (keys.length <= 0xffff) out.push(0xde, keys.length >> 8, keys.length & 0xff);
            else out.push(0xdf, (keys.length >>> 24) & 0xff, (keys.length >>> 16) & 0xff, (keys.length >>> 8) & 0xff, keys.length & 0xff);
            for (let i = 0; i < keys.length; i++) {
                packStr(keys[i], out);
                packValue(value[keys[i]], out);
            }
            return;
        }
        packStr(String(value), out);
    }

    function packMsgpack(payload) {
        const out = [];
        packValue(payload == null ? {} : payload, out);
        return new Uint8Array(out);
    }

    function unpackFrame(data) {
        const bytes = asBytes(data);
        if (!bytes || bytes.length < HEADER) throw new Error('short_frame');
        const ver = bytes[0];
        if (ver !== PROTO) throw new Error('bad_proto');
        const cmd = bytes[1];
        const seq = readI16(bytes, 2);
        const opcode = readI16(bytes, 4);
        const factor = bytes[6];
        const len = readU24(bytes, 7);
        if (bytes.length < HEADER + len) throw new Error('short_body');
        let body = bytes.subarray(HEADER, HEADER + len);
        if (factor > 0 && body.length) {
            try {
                body = lz4Decompress(body, len * factor);
            } catch (err) {
                if (!(body[0] >= 0x80 && body[0] <= 0x8f) && body[0] !== 0xde && body[0] !== 0xdf && body[0] !== 0xc0) {
                    throw err;
                }
            }
        }
        return {
            ver: ver,
            cmd: cmd,
            seq: seq,
            opcode: opcode,
            payload: unpackMsgpack(body),
        };
    }

    function packFrame(frame) {
        const payload = packMsgpack(frame && frame.payload);
        const out = new Uint8Array(HEADER + payload.length);
        out[0] = PROTO;
        out[1] = (frame && frame.cmd) || 0;
        const seq = (frame && frame.seq) || 0;
        const opcode = (frame && frame.opcode) || 0;
        out[2] = (seq >> 8) & 0xff;
        out[3] = seq & 0xff;
        out[4] = (opcode >> 8) & 0xff;
        out[5] = opcode & 0xff;
        out[6] = 0;
        out[7] = (payload.length >> 16) & 0xff;
        out[8] = (payload.length >> 8) & 0xff;
        out[9] = payload.length & 0xff;
        out.set(payload, HEADER);
        return out;
    }

    const api = {
        unpackFrame: unpackFrame,
        packFrame: packFrame,
        unpackMsgpack: unpackMsgpack,
        packMsgpack: packMsgpack,
        lz4Decompress: lz4Decompress,
    };
    root.__fsMaxUnpackFrame = unpackFrame;
    root.__fsMaxPackFrame = packFrame;
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
})(typeof globalThis !== 'undefined' ? globalThis : this);

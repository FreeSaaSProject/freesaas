'use strict';

const assert = require('assert');
const codec = require('../max-codec.js');

function frame(cmd, seq, opcode, payload, factor, body) {
    const out = Buffer.alloc(10 + body.length);
    out[0] = 10;
    out[1] = cmd;
    out.writeInt16BE(seq, 2);
    out.writeInt16BE(opcode, 4);
    out[6] = factor;
    out[7] = (body.length >> 16) & 0xff;
    out[8] = (body.length >> 8) & 0xff;
    out[9] = body.length & 0xff;
    body.copy(out, 10);
    return out;
}

const packed = codec.packFrame({
    cmd: 0,
    seq: 3,
    opcode: 64,
    payload: { chatId: 42, message: { text: 'hi', cid: 1 } },
});
const round = codec.unpackFrame(packed);
assert.strictEqual(round.opcode, 64);
assert.strictEqual(round.seq, 3);
assert.strictEqual(round.payload.chatId, 42);
assert.strictEqual(round.payload.message.text, 'hi');

const big = '123456789012345678';
const bigBody = codec.packMsgpack({ id: big, time: 1700000000000 });
const bigPacket = codec.unpackFrame(frame(1, 1, 128, null, 0, Buffer.from(bigBody)));
assert.strictEqual(String(bigPacket.payload.id), big);

const raw = codec.packMsgpack({ chats: [{ id: 7, type: 'DIALOG', title: 'A' }] });
function lz4Literals(src) {
    const out = [];
    if (src.length < 15) {
        out.push(src.length << 4);
    } else {
        out.push(0xf0);
        let rest = src.length - 15;
        while (rest >= 255) {
            out.push(255);
            rest -= 255;
        }
        out.push(rest);
    }
    for (let i = 0; i < src.length; i++) out.push(src[i]);
    return Buffer.from(out);
}
const compressed = lz4Literals(raw);
const factor = Math.max(1, Math.ceil(raw.length / compressed.length));
const lz = codec.unpackFrame(frame(1, 2, 19, null, factor, compressed));
assert.strictEqual(lz.opcode, 19);
assert.strictEqual(lz.payload.chats[0].type, 'DIALOG');

const plain = codec.lz4Decompress(compressed, compressed.length * factor);
assert.strictEqual(Buffer.from(plain).subarray(0, raw.length).equals(Buffer.from(raw)), true);

const matched = Buffer.from([
    0x40, 0x61, 0x62, 0x63, 0x64,
    0x04, 0x00,
    0x00,
]);
assert.strictEqual(Buffer.from(codec.lz4Decompress(matched, 8)).toString(), 'abcdabcd');

console.log('ok');

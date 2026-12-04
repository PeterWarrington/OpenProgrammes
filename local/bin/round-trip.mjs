// The node half of local/bin/document-round-trip.sh.
//
// Two jobs, one module, because they have to be the same two functions the
// browser bundle uses - importing them from assets/js-admin/editor is the
// whole point. A reimplementation here would prove nothing.
//
//   round-trip.mjs <in.json> <out.json>        build the save payload
//   round-trip.mjs --compare <a.json> <b.json> compare two API answers

import { readFileSync, writeFileSync } from 'fs';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';
import assert from 'assert';

const here = dirname(fileURLToPath(import.meta.url));
const editorDir = resolve(here, '../../assets/js-admin/editor');

const { documentFromApi, documentToApi } = await import(resolve(editorDir, 'serialise.js'));

const args = process.argv.slice(2);

/**
 * What is compared: everything the database stores.
 *
 * `html` is left out, and only `html`. It is the block's markup as the public
 * template renders it, built fresh on every read, and several of those
 * templates put a random number in an element id - so two reads of an
 * unchanged document differ in it. The structural-identity check is what
 * covers that markup; this check covers the stored fields.
 */
function comparable(answer) {
    return {
        document: answer.document,
        rows: (answer.rows || []).map((row) => ({
            id: row.id, key: row.key, position: row.position,
        })),
        blocks: (answer.blocks || []).map((block) => ({
            id: block.id,
            key: block.key,
            rowKey: block.rowKey,
            slot: block.slot,
            position: block.position,
            type: block.type,
            payload: block.payload,
        })),
        keyFacts: answer.keyFacts || [],
    };
}

if (args[0] === '--compare') {
    const a = comparable(JSON.parse(readFileSync(args[1], 'utf8')));
    const b = comparable(JSON.parse(readFileSync(args[2], 'utf8')));

    try {
        assert.deepStrictEqual(b, a);
    } catch (error) {
        console.log('FAIL  the document changed through the round trip:');
        console.log(error.message.split('\n').slice(0, 40).join('\n'));
        process.exit(1);
    }

    process.exit(0);
}

const answer = JSON.parse(readFileSync(args[0], 'utf8'));
const doc = documentFromApi(answer);
const payload = documentToApi(doc);

// The save takes the document's own fields too, and sending them back
// unchanged is part of the assertion: a save that quietly dropped the title
// would otherwise pass.
writeFileSync(args[1], JSON.stringify({
    document: {
        title: answer.document.title,
        shortSynopsis: answer.document.shortSynopsis,
        longSynopsis: answer.document.longSynopsis,
        tagline: answer.document.tagline,
        imagePid: answer.document.imagePid,
        portraitImagePid: answer.document.portraitImagePid,
        brandingId: answer.document.brandingId,
        position: answer.document.position,
        groupSize: answer.document.groupSize,
        profileType: answer.document.profileType,
        parentId: answer.document.parentId,
        programmeId: answer.document.programmeId,
    },
    rows: payload.rows,
    blocks: payload.blocks,
    keyFacts: answer.keyFacts || [],
}, null, 2));

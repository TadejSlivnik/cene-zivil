import { test } from 'node:test';
import assert from 'node:assert/strict';
import { validateEan } from '../../assets/js/ean.js';

test('accepts a valid EAN-13', () => {
    assert.deepEqual(validateEan('4006381333931'), { code: '4006381333931', error: null });
});

test('accepts a valid EAN-8', () => {
    assert.deepEqual(validateEan('96385074'), { code: '96385074', error: null });
});

test('strips whitespace before validating', () => {
    assert.deepEqual(validateEan(' 4006 3813 33931 '), { code: '4006381333931', error: null });
});

test('rejects a wrong EAN-13 check digit', () => {
    assert.equal(validateEan('4006381333932').error, 'checksum');
});

test('rejects a wrong EAN-8 check digit', () => {
    assert.equal(validateEan('96385075').error, 'checksum');
});

test('reports an empty string as empty', () => {
    assert.equal(validateEan('').error, 'empty');
});

test('reports whitespace only as empty', () => {
    assert.equal(validateEan('   ').error, 'empty');
});

test('rejects too short input', () => {
    assert.equal(validateEan('123').error, 'format');
});

test('rejects non-digits', () => {
    assert.equal(validateEan('400638133393a').error, 'format');
});

test('rejects 14 digits', () => {
    assert.equal(validateEan('40063813339310').error, 'format');
});

test('rejects a 12-digit UPC-A', () => {
    assert.equal(validateEan('012345678905').error, 'format');
});

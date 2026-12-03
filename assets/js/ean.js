/**
 * Validates an EAN-8 or EAN-13 barcode.
 *
 * Returns { code, error }: `code` is the input with all whitespace removed,
 * `error` is null (valid), 'empty', 'format' (not exactly 8 or 13 digits) or 'checksum'.
 */
export function validateEan(raw) {
    const code = String(raw ?? '').replace(/\s+/g, '');

    if (code === '') {
        return { code, error: 'empty' };
    }

    if (!/^(?:\d{8}|\d{13})$/.test(code)) {
        return { code, error: 'format' };
    }

    let sum = 0;
    for (let i = code.length - 2, weight = 3; i >= 0; i--, weight = 4 - weight) {
        sum += Number(code[i]) * weight;
    }

    const check = (10 - (sum % 10)) % 10;

    return { code, error: check === Number(code[code.length - 1]) ? null : 'checksum' };
}

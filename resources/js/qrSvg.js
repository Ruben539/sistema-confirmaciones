/**
 * Minimal QR code generator (ISO/IEC 18004: byte mode, error correction M, versions 1 to 6) with no
 * dependencies, so printed bracelets never send their codes to an outside QR service.
 * Holds up to 106 bytes; bracelet codes are 32 characters.
 */

const VERSIONS_M = [
    { version: 1, size: 21, dataCodewords: 16, ecPerBlock: 10, blocks: 1, alignment: [] },
    { version: 2, size: 25, dataCodewords: 28, ecPerBlock: 16, blocks: 1, alignment: [6, 18] },
    { version: 3, size: 29, dataCodewords: 44, ecPerBlock: 26, blocks: 1, alignment: [6, 22] },
    { version: 4, size: 33, dataCodewords: 64, ecPerBlock: 18, blocks: 2, alignment: [6, 26] },
    { version: 5, size: 37, dataCodewords: 86, ecPerBlock: 24, blocks: 2, alignment: [6, 30] },
    { version: 6, size: 41, dataCodewords: 108, ecPerBlock: 16, blocks: 4, alignment: [6, 34] },
];

const GF_EXP = new Uint8Array(512);
const GF_LOG = new Uint8Array(256);

(function initGf256() {
    let x = 1;
    for (let i = 0; i < 255; i++) {
        GF_EXP[i] = x;
        GF_LOG[x] = i;
        x <<= 1;
        if (x & 0x100) {
            x ^= 0x11d;
        }
    }
    for (let i = 255; i < 512; i++) {
        GF_EXP[i] = GF_EXP[i - 255];
    }
})();

const gfMul = (a, b) => (a === 0 || b === 0 ? 0 : GF_EXP[GF_LOG[a] + GF_LOG[b]]);

function generatorPolynomial(degree) {
    let poly = [1];
    for (let i = 0; i < degree; i++) {
        const factor = [1, GF_EXP[i]];
        const next = new Array(poly.length + 1).fill(0);
        for (let a = 0; a < poly.length; a++) {
            for (let b = 0; b < factor.length; b++) {
                next[a + b] ^= gfMul(poly[a], factor[b]);
            }
        }
        poly = next;
    }
    return poly;
}

function reedSolomon(data, ecLength) {
    const gen = generatorPolynomial(ecLength);
    const rest = new Array(ecLength).fill(0);
    for (const byte of data) {
        const factor = byte ^ rest.shift();
        rest.push(0);
        if (factor !== 0) {
            for (let i = 0; i < ecLength; i++) {
                rest[i] ^= gfMul(gen[i + 1], factor);
            }
        }
    }
    return rest;
}

function formatBits(mask) {
    // Level M = 00 in the 2 high bits of the 5-bit format field
    const data = mask & 0x07;
    let rem = data << 10;
    for (let i = 4; i >= 0; i--) {
        if (rem & (1 << (i + 10))) {
            rem ^= 0x537 << i;
        }
    }
    return ((data << 10) | rem) ^ 0x5412;
}

function buildCodewords(bytes, cfg) {
    const bits = [];
    const addBits = (value, count) => {
        for (let i = count - 1; i >= 0; i--) {
            bits.push((value >> i) & 1);
        }
    };

    // Byte mode (0100) + 8-bit length + payload
    addBits(0b0100, 4);
    addBits(bytes.length, 8);
    for (const byte of bytes) {
        addBits(byte, 8);
    }

    const capacityBits = cfg.dataCodewords * 8;
    addBits(0, Math.min(4, capacityBits - bits.length));
    while (bits.length % 8 !== 0) {
        bits.push(0);
    }

    const data = [];
    for (let i = 0; i < bits.length; i += 8) {
        let byte = 0;
        for (let j = 0; j < 8; j++) {
            byte = (byte << 1) | bits[i + j];
        }
        data.push(byte);
    }

    const padding = [0xec, 0x11];
    for (let i = 0; data.length < cfg.dataCodewords; i++) {
        data.push(padding[i % 2]);
    }

    // Split in blocks and interleave
    const blockSize = cfg.dataCodewords / cfg.blocks;
    const dataBlocks = [];
    const ecBlocks = [];
    for (let b = 0; b < cfg.blocks; b++) {
        const block = data.slice(b * blockSize, (b + 1) * blockSize);
        dataBlocks.push(block);
        ecBlocks.push(reedSolomon(block, cfg.ecPerBlock));
    }

    const result = [];
    for (let i = 0; i < blockSize; i++) {
        for (let b = 0; b < cfg.blocks; b++) {
            result.push(dataBlocks[b][i]);
        }
    }
    for (let i = 0; i < cfg.ecPerBlock; i++) {
        for (let b = 0; b < cfg.blocks; b++) {
            result.push(ecBlocks[b][i]);
        }
    }
    return result;
}

function maskApplies(mask, row, col) {
    switch (mask) {
        case 0: return (row + col) % 2 === 0;
        case 1: return row % 2 === 0;
        case 2: return col % 3 === 0;
        case 3: return (row + col) % 3 === 0;
        case 4: return (Math.floor(row / 2) + Math.floor(col / 3)) % 2 === 0;
        case 5: return ((row * col) % 2) + ((row * col) % 3) === 0;
        case 6: return (((row * col) % 2) + ((row * col) % 3)) % 2 === 0;
        default: return (((row + col) % 2) + ((row * col) % 3)) % 2 === 0;
    }
}

function writeFormat(matrix, mask) {
    const n = matrix.length;
    const format = formatBits(mask);
    const bit = (i) => (format >> i) & 1;

    // Around the top-left finder
    const coordsA = [[8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8], [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8]];
    // Around the bottom-left and top-right finders
    const coordsB = [[n - 1, 8], [n - 2, 8], [n - 3, 8], [n - 4, 8], [n - 5, 8], [n - 6, 8], [n - 7, 8], [8, n - 8], [8, n - 7], [8, n - 6], [8, n - 5], [8, n - 4], [8, n - 3], [8, n - 2], [8, n - 1]];

    for (let i = 0; i < 15; i++) {
        const value = bit(14 - i);
        const [ra, ca] = coordsA[i];
        const [rb, cb] = coordsB[i];
        matrix[ra][ca] = value;
        matrix[rb][cb] = value;
    }
}

function penalty(matrix) {
    const n = matrix.length;
    let points = 0;

    // Rule 1: horizontal and vertical runs of 5 or more
    for (let r = 0; r < n; r++) {
        let runH = 1;
        let runV = 1;
        for (let c = 1; c < n; c++) {
            if (matrix[r][c] === matrix[r][c - 1]) {
                runH++;
                if (runH === 5) points += 3;
                else if (runH > 5) points += 1;
            } else {
                runH = 1;
            }
            if (matrix[c][r] === matrix[c - 1][r]) {
                runV++;
                if (runV === 5) points += 3;
                else if (runV > 5) points += 1;
            } else {
                runV = 1;
            }
        }
    }

    // Rule 2: 2x2 blocks of the same color
    for (let r = 0; r < n - 1; r++) {
        for (let c = 0; c < n - 1; c++) {
            const v = matrix[r][c];
            if (v === matrix[r][c + 1] && v === matrix[r + 1][c] && v === matrix[r + 1][c + 1]) {
                points += 3;
            }
        }
    }

    // Rule 4: balance of dark and light modules
    let dark = 0;
    for (let r = 0; r < n; r++) {
        for (let c = 0; c < n; c++) {
            if (matrix[r][c] === 1) dark++;
        }
    }
    points += Math.floor(Math.abs((dark * 100) / (n * n) - 50) / 5) * 10;

    return points;
}

/**
 * Boolean module matrix of a standard QR code (without the quiet zone).
 */
export function qrMatrix(text) {
    const bytes = new TextEncoder().encode(text);
    const cfg = VERSIONS_M.find((v) => bytes.length + 2 <= v.dataCodewords);
    if (!cfg) {
        throw new Error('El texto es demasiado largo para el código QR.');
    }

    const n = cfg.size;
    const matrix = Array.from({ length: n }, () => new Array(n).fill(0));
    const reserved = Array.from({ length: n }, () => new Array(n).fill(false));
    const set = (r, c, dark) => {
        if (r >= 0 && r < n && c >= 0 && c < n) {
            matrix[r][c] = dark ? 1 : 0;
            reserved[r][c] = true;
        }
    };

    // Finder patterns (3 corners) + separators
    const finder = (row, col) => {
        for (let dr = -1; dr <= 7; dr++) {
            for (let dc = -1; dc <= 7; dc++) {
                const edge = dr === -1 || dr === 7 || dc === -1 || dc === 7;
                const dark = !edge && (dr === 0 || dr === 6 || dc === 0 || dc === 6 || (dr >= 2 && dr <= 4 && dc >= 2 && dc <= 4));
                set(row + dr, col + dc, dark);
            }
        }
    };
    finder(0, 0);
    finder(0, n - 7);
    finder(n - 7, 0);

    // Alignment patterns
    for (const ar of cfg.alignment) {
        for (const ac of cfg.alignment) {
            if (reserved[ar][ac]) continue;
            for (let dr = -2; dr <= 2; dr++) {
                for (let dc = -2; dc <= 2; dc++) {
                    set(ar + dr, ac + dc, Math.max(Math.abs(dr), Math.abs(dc)) !== 1);
                }
            }
        }
    }

    // Timing patterns
    for (let i = 8; i < n - 8; i++) {
        set(6, i, i % 2 === 0);
        set(i, 6, i % 2 === 0);
    }

    // Fixed dark module + reserved format bits
    set(4 * cfg.version + 9, 8, true);
    for (let i = 0; i < 9; i++) {
        reserved[8][i] = true;
        reserved[i][8] = true;
    }
    for (let i = n - 8; i < n; i++) {
        reserved[8][i] = true;
        reserved[i][8] = true;
    }

    // Data bits in zigzag
    const codewords = buildCodewords(bytes, cfg);
    let bitIndex = 0;
    let upwards = true;
    for (let col = n - 1; col > 0; col -= 2) {
        if (col === 6) col--;
        for (let step = 0; step < n; step++) {
            const row = upwards ? n - 1 - step : step;
            for (let dc = 0; dc < 2; dc++) {
                const c = col - dc;
                if (reserved[row][c]) continue;
                const byte = codewords[Math.floor(bitIndex / 8)] ?? 0;
                matrix[row][c] = (byte >> (7 - (bitIndex % 8))) & 1;
                bitIndex++;
            }
        }
        upwards = !upwards;
    }

    // Pick the best mask (0..7)
    let best = matrix;
    let bestScore = Infinity;
    for (let mask = 0; mask < 8; mask++) {
        const candidate = matrix.map((row, r) => row.map((value, c) => (reserved[r][c] ? value : value ^ (maskApplies(mask, r, c) ? 1 : 0))));
        writeFormat(candidate, mask);
        const score = penalty(candidate);
        if (score < bestScore) {
            bestScore = score;
            best = candidate;
        }
    }

    return best.map((row) => row.map((v) => v === 1));
}

/**
 * SVG markup of a QR code with the standard 4-module quiet zone. The size comes from the CSS of the
 * document it goes into (it scales without losing sharpness when printed).
 */
export function qrSvgMarkup(text, { color = '#000', background = '#fff' } = {}) {
    const matrix = qrMatrix(text);
    const margin = 4;
    const n = matrix.length;
    const view = n + margin * 2;
    let path = '';
    for (let r = 0; r < n; r++) {
        for (let c = 0; c < n; c++) {
            if (matrix[r][c]) path += `M${c + margin},${r + margin}h1v1h-1z`;
        }
    }
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${view} ${view}" shape-rendering="crispEdges"><rect width="${view}" height="${view}" fill="${background}"/><path d="${path}" fill="${color}"/></svg>`;
}

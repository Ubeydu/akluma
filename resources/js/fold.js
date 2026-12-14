/**
 * Text made comparable for the search boxes: lowercased without accents, and with the
 * Turkish dotless i folded, so "turk" finds "Türk lirası" and "lirasi" finds it too.
 * A capital İ lowercases to an i with a combining dot, which goes with the other accents.
 */
export function fold(text) {
    return text.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/ı/g, 'i');
}

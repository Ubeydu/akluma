/**
 * The search box on the public FAQ page (#913). The page renders every question and
 * answer; this reads their text from the rows once and then only shows and hides what is
 * already there. No row is ever removed, and nothing is written into one, so the text the
 * admin typed stays escaped.
 *
 * A row matches when the query is in its question or its answer. Every row whose answer
 * holds the query is opened, and every other row is closed, each time the query changes.
 * A group with no matching row is hidden with its heading.
 *
 * Each match is painted with the CSS Custom Highlight API (::highlight(faq-search) in
 * app.css), which marks ranges of the existing text and adds no element. A browser
 * without it filters the same way and paints nothing.
 */

import { fold } from './fold';

const HIGHLIGHT = 'faq-search';

// French rows carry a no-break space before ? ! : and ; (Faq::display()), and a visitor
// types an ordinary one.
function searchable(text) {
    return fold(text.replace(/\u00a0/g, ' '));
}

/**
 * The searchable form of a text, with the place each of its characters came from.
 * Folding changes lengths ("é" stays one character but "İ" becomes one from two units,
 * and a separate accent disappears), so starts[i] is where character i of the folded
 * text begins in the original, and starts[folded.length] is the original's length.
 */
export function foldWithOffsets(text) {
    let folded = '';
    const starts = [];
    let offset = 0;

    for (const character of text) {
        const piece = searchable(character);

        for (let i = 0; i < piece.length; i += 1) {
            starts.push(offset);
        }

        folded += piece;
        offset += character.length;
    }

    starts.push(offset);

    return { folded, starts };
}

// Where a part of a row keeps its text: the one text node Blade rendered into it.
function readPart(element) {
    const node = [...element.childNodes].find((child) => child.nodeType === Node.TEXT_NODE) ?? null;

    return { node, ...foldWithOffsets(node?.textContent ?? '') };
}

function rangesIn(part, needle) {
    const ranges = [];
    let at = part.folded.indexOf(needle);

    while (at !== -1) {
        const range = new Range();
        range.setStart(part.node, part.starts[at]);
        range.setEnd(part.node, part.starts[at + needle.length]);
        ranges.push(range);

        at = part.folded.indexOf(needle, at + needle.length);
    }

    return ranges;
}

export function registerFaqSearch(Alpine) {
    Alpine.data('faqSearch', ({ labels }) => {
        let rows = [];
        let groups = [];
        const canHighlight = typeof Highlight !== 'undefined' && Boolean(globalThis.CSS?.highlights);

        return {
            query: '',
            count: 0,

            init() {
                rows = [...this.$root.querySelectorAll('[data-faq-row]')].map((row) => ({
                    row,
                    question: readPart(row.querySelector('[data-faq-question]')),
                    answer: readPart(row.querySelector('[data-faq-answer]')),
                }));
                groups = [...this.$root.querySelectorAll('[data-faq-group]')];

                this.$watch('query', () => this.filter());
            },

            get needle() {
                return searchable(this.query.trim());
            },

            get active() {
                return this.needle !== '';
            },

            get none() {
                return this.active && this.count === 0;
            },

            // Zero has its own label because French counts it in the singular ("0 question").
            get status() {
                if (this.count === 0) {
                    return labels.zero;
                }

                return (this.count === 1 ? labels.one : labels.other).replace(':count', this.count);
            },

            clear() {
                this.query = '';
                this.$refs.search.focus();
            },

            filter() {
                const needle = this.needle;
                const ranges = [];
                let count = 0;

                for (const { row, question, answer } of rows) {
                    const inQuestion = needle !== '' && question.folded.includes(needle);
                    const inAnswer = needle !== '' && answer.folded.includes(needle);
                    const visible = needle === '' || inQuestion || inAnswer;

                    row.hidden = !visible;
                    row.open = inAnswer;

                    if (visible) {
                        count += 1;
                    }

                    if (canHighlight && (inQuestion || inAnswer)) {
                        ranges.push(...rangesIn(question, needle), ...rangesIn(answer, needle));
                    }
                }

                for (const group of groups) {
                    group.hidden = group.querySelector('[data-faq-row]:not([hidden])') === null;
                }

                if (canHighlight) {
                    if (ranges.length > 0) {
                        CSS.highlights.set(HIGHLIGHT, new Highlight(...ranges));
                    } else {
                        CSS.highlights.delete(HIGHLIGHT);
                    }
                }

                this.count = count;
            },
        };
    });
}

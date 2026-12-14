/**
 * Fits a chat textarea's height to its text (#771), so a long message stays editable.
 * The textarea's CSS max-height caps the growth, after which it scrolls. Returns whether
 * the text runs past one line, so the box can swap its pill corners for softer ones.
 */
export function growTextarea(textarea) {
    if (!textarea) {
        return false;
    }

    textarea.style.height = 'auto';
    textarea.style.height = `${textarea.scrollHeight}px`;

    return textarea.scrollHeight > textarea.clientHeight + 1 || textarea.offsetHeight > 48;
}

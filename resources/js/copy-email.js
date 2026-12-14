/**
 * The copy button next to contact@akluma.com on the About, Privacy and Terms pages. It
 * copies the address from the .help-email next to it. Until #771 this lived in
 * help-popup.js, which the support chat replaced.
 */
export function registerCopyEmailButtons() {
    document.querySelectorAll('.help-copy-btn').forEach((button) => {
        const email = button.parentElement?.querySelector('.help-email');
        if (!email) {
            return;
        }

        button.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(email.textContent.trim());
            } catch {
                return;
            }
            button.classList.add('copied');
            setTimeout(() => button.classList.remove('copied'), 1000);
        });
    });
}

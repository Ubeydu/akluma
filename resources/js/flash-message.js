/**
 * Function to display a flash message dynamically
 *
 * An error is announced to screen readers and stays until it is closed, so a saver or a
 * browser agent that looks a moment later still learns the action failed (#1134). Other
 * messages fade after 8 seconds.
 */
export function showFlashMessage(message, type = 'success') {
    // Remove existing flash messages
    const existingFlash = document.getElementById('flash-message');
    if (existingFlash) {
        existingFlash.remove();
    }

    // Color and label map
    const config = {
        success: {
            bg: "bg-green-100 border-green-400 text-green-700",
            label: window.piggyBankTranslations['success'] || "Success"
        },
        error: {
            bg: "bg-red-100 border-red-400 text-red-700",
            label: window.piggyBankTranslations['error'] || "Error"
        }
    };

    const c = config[type] || config.success;

    const flashMessageContainer = document.createElement('div');
    flashMessageContainer.id = "flash-message";
    flashMessageContainer.setAttribute('role', type === 'error' ? 'alert' : 'status');
    flashMessageContainer.className = `${c.bg} border px-4 py-3 rounded shadow-lg`;
    flashMessageContainer.style.position = "fixed";
    flashMessageContainer.style.top = "20px";
    flashMessageContainer.style.left = "50%";
    flashMessageContainer.style.transform = "translateX(-50%)";
    flashMessageContainer.style.width = "calc(min(384px, 90vw))";
    flashMessageContainer.style.zIndex = "50";
    flashMessageContainer.style.paddingRight = "3rem"; // Make room for close button

    flashMessageContainer.innerHTML = `
        <strong class="font-bold">${c.label}</strong>
        <span class="block sm:inline">${message}</span>
        <button class="absolute top-0 bottom-0 right-0 px-4 py-3 cursor-pointer text-2xl leading-none" onclick="this.parentElement.remove();">
            &times;
        </button>
    `;

    document.body.prepend(flashMessageContainer);

    if (type === 'error') {
        return;
    }

    setTimeout(() => {
        if (flashMessageContainer) {
            flashMessageContainer.style.opacity = "0";
            setTimeout(() => flashMessageContainer.remove(), 500);
        }
    }, 8000);
}

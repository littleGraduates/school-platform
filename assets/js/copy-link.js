// Buttons with data-copy="text" put that text on the clipboard.
document.querySelectorAll('[data-copy]').forEach(button => {
    const label = button.textContent;
    button.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(button.dataset.copy);
            button.textContent = 'Copied';
        } catch (error) {
            // Old phones and app windows without clipboard access.
            window.prompt('Copy this link', button.dataset.copy);
        }
        setTimeout(() => { button.textContent = label; }, 1500);
    });
});

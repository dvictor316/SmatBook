(() => {
    const trigger = document.querySelector('[data-registration-guide]');
    const guide = document.getElementById('business-registration-guide');

    if (!trigger || typeof guide?.showModal !== 'function') {
        return;
    }

    trigger.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
        }

        guide.showModal();
        event.preventDefault();
        document.documentElement.classList.add('registration-guide-open');
    });

    guide.addEventListener('close', () => {
        document.documentElement.classList.remove('registration-guide-open');
        trigger.focus({ preventScroll: true });
    });
})();

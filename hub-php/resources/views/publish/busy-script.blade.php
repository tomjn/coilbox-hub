{{-- While a form sends, its submit button says what is happening and cannot
     be pressed twice, and the form is marked busy so screen readers know and
     `Ui::button` dims it in a `group` form. All of it is undone when the
     browser restores this page from its history cache. --}}
<script>
    for (const button of document.querySelectorAll('[data-busy-label]')) {
        const idle = button.textContent;
        const form = button.form;
        form?.addEventListener('submit', () => {
            button.disabled = true;
            button.textContent = button.dataset.busyLabel;
            form.setAttribute('aria-busy', 'true');
        });
        window.addEventListener('pageshow', (event) => {
            if (!event.persisted) return;
            button.disabled = false;
            button.textContent = idle;
            form?.removeAttribute('aria-busy');
        });
    }
</script>

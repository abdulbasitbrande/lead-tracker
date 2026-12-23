import './bootstrap';

// Phone sheets (x-app-tabbar's "More", a lead's details): drag the grip down to close. Livewire brings Alpine.
// Usage: <div class="app-sheet-grip" x-sheet-drag="open = false"> inside an .app-sheet
document.addEventListener('alpine:init', () => {
    window.Alpine.directive('sheet-drag', (el, { expression }, { evaluateLater, cleanup }) => {
        const close = evaluateLater(expression);
        const sheet = el.closest('.app-sheet');
        let from = null;
        let moved = 0;

        const start = (event) => {
            from = event.touches[0].clientY;
            moved = 0;
            sheet.style.transition = 'none';
        };
        const move = (event) => {
            if (from === null) return;
            moved = Math.max(0, event.touches[0].clientY - from);
            sheet.style.transform = `translateY(${moved}px)`;
        };
        const end = () => {
            if (from === null) return;
            from = null;
            sheet.style.transition = '';
            sheet.style.transform = '';
            if (moved > 80) close();
        };

        el.addEventListener('touchstart', start, { passive: true });
        el.addEventListener('touchmove', move, { passive: true });
        el.addEventListener('touchend', end);
        el.addEventListener('touchcancel', end);
        cleanup(() => {
            el.removeEventListener('touchstart', start);
            el.removeEventListener('touchmove', move);
            el.removeEventListener('touchend', end);
            el.removeEventListener('touchcancel', end);
        });
    });
});

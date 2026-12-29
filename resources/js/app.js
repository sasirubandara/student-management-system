import './teaching-assignments.js';
import './report-exports.js';

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('form[data-confirm]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!window.confirm(form.dataset.confirm)) event.preventDefault();
        });
    });

    document.querySelectorAll('button[data-print]').forEach(button => {
        button.addEventListener('click', () => window.print());
    });

    document.querySelectorAll('[data-chart-width]').forEach(segment => {
        const width = Number(segment.dataset.chartWidth);
        if (Number.isFinite(width) && width >= 0 && width <= 100) {
            segment.style.width = width + '%';
        }
    });
});

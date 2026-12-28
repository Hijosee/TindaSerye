// Phone helpers: label table cells so rows can show as cards, and close the menu on outside taps
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('table').forEach(table => {
        const titles = [...table.querySelectorAll('thead th')].map(th => th.textContent.trim());
        if (!titles.length) return;
        table.classList.add('stack');
        table.querySelectorAll('tbody tr').forEach(row => {
            [...row.children].forEach((cell, i) => {
                if (cell.colSpan === 1) cell.dataset.label = titles[i] || '';
            });
        });
    });
    document.addEventListener('click', e => {
        const side = document.getElementById('sidebar');
        if (side && side.classList.contains('open') && !side.contains(e.target) && !e.target.closest('#menuBtn')) {
            side.classList.remove('open');
        }
    });
});
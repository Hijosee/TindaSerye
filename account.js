// Turns the name in the top right corner into a menu
(() => {
    const chip = document.querySelector('.user-chip')
        || [...document.querySelectorAll('header div, .topbar div')].reverse().find(d => /^\s*\S?\s*admin\w*\s*$/i.test(d.textContent) && d.children.length >= 1);
    if (!chip) return;

    const make = (tag, cls, text) => {
        const el = document.createElement(tag);
        if (cls) el.className = cls;
        if (text !== undefined) el.textContent = text;
        return el;
    };
    const peso = n => '₱' + n.toLocaleString('en-PH', { minimumFractionDigits: 2 });
    const line = (left, right) => {
        const row = make('div', 'acct-row');
        row.append(make('span', '', left), make('b', '', right));
        return row;
    };

    const menu = make('div', 'acct-menu');
    menu.hidden = true;
    document.body.append(menu);
    chip.classList.add('acct-chip');
    chip.tabIndex = 0;
    chip.setAttribute('role', 'button');
    chip.setAttribute('aria-expanded', 'false');

    const close = () => { menu.hidden = true; chip.setAttribute('aria-expanded', 'false'); };

    async function open() {
        const box = chip.getBoundingClientRect();
        menu.style.top = (box.bottom + window.scrollY + 8) + 'px';
        menu.style.right = Math.max(12, document.documentElement.clientWidth - box.right) + 'px';
        menu.replaceChildren(make('div', 'acct-label', 'Loading…'));
        menu.hidden = false;
        chip.setAttribute('aria-expanded', 'true');
        const parts = [];
        try {
            const data = await (await fetch('withdrawals.php?json=1')).json();
            parts.push(make('div', 'acct-name', data.me));
            parts.push(make('div', 'acct-label', 'Money taken'));
            Object.entries(data.totals).forEach(([name, sum]) => parts.push(line(name === data.me ? name + ' (you)' : name, peso(sum))));
            parts.push(make('div', 'acct-label', 'Your latest'));
            if (!data.recent.length) parts.push(make('div', 'acct-row', 'Nothing yet'));
            data.recent.forEach(r => parts.push(line(r.date + (r.note ? ' · ' + r.note : ''), peso(r.amount))));
        } catch {
            parts.push(make('div', 'acct-row', 'Could not load the amounts.'));
        }
        const record = make('a', 'acct-link', 'Record or view all');
        record.href = 'withdrawals.php';
        const out = make('a', 'acct-link out', 'Log out');
        out.href = 'logout.php';
        menu.replaceChildren(...parts, record, out);
    }

    chip.addEventListener('click', () => menu.hidden ? open() : close());
    chip.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); chip.click(); } });
    document.addEventListener('click', e => { if (!menu.contains(e.target) && !chip.contains(e.target)) close(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });
})();
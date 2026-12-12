// Filter the permission-checked catalog in place. Keep the original disclosure state.
(() => {
    const search = document.querySelector('.directory-search');
    const input = search.querySelector('input');
    const clear = search.querySelector('button');
    const status = document.querySelector('.directory-result');
    const groups = [...document.querySelectorAll('.school-directory .app-group')].map(group => ({
        group,
        count: group.querySelector('summary span'),
        apps: [...group.querySelectorAll('li')].map(item => ({
            item,
            text: ['.app-name', '.app-subtitle'].map(key => item.querySelector(key).textContent).join(' ').toLowerCase()
        }))
    }));
    let filtering = false;
    function update() {
        const query = input.value.trim().toLowerCase();
        let total = 0;
        for (const section of groups) {
            const { group, apps, count } = section;
            if (!filtering) section.expanded = group.open;
            let matches = 0;
            for (const { item, text } of apps) {
                item.hidden = !text.includes(query);
                if (!item.hidden) matches++;
            }
            group.hidden = !matches;
            group.open = query ? matches > 0 : section.expanded;
            count.textContent = matches;
            total += matches;
        }
        filtering = !!query;
        clear.hidden = !input.value;
        status.textContent = !query ? '' : total ? total + (total === 1 ? ' app found' : ' apps found')
            : 'No matching apps. Try another word or clear the search.';
    }
    input.addEventListener('input', update);
    clear.addEventListener('click', () => {
        input.value = '';
        update();
        input.focus();
    });
    search.hidden = false;
    update();
})();

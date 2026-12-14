/* ========================================
   SEARCHABLE DROPDOWN - STUDENT & EXAMINER
======================================== */

function initProposalCombobox(combo) {

    const input = combo.querySelector('.proposal-combo-input');
    const list = combo.querySelector('.proposal-combo-list');
    const options = Array.from(
        combo.querySelectorAll('.proposal-combo-option')
    );
    const emptyMessage = combo.querySelector('.proposal-combo-empty');

    const hiddenInput = document.getElementById(
        combo.dataset.target
    );

    const form = combo.closest('form');

    if (!input || !list || !hiddenInput || !form) {
        return;
    }

    let activeIndex = -1;

    function getVisibleOptions() {
        return options.filter(option => !option.hidden);
    }

    function setActive(index) {

        const visible = getVisibleOptions();

        activeIndex = index;

        options.forEach(option => {
            option.classList.remove('is-active');
        });

        input.removeAttribute('aria-activedescendant');

        if (index >= 0 && visible[index]) {

            const active = visible[index];

            active.classList.add('is-active');

            input.setAttribute(
                'aria-activedescendant',
                active.id
            );

            active.scrollIntoView({
                block: 'nearest'
            });
        }
    }

    function openDropdown(showAll = false) {

        list.hidden = false;
        input.setAttribute('aria-expanded', 'true');

        if (showAll) {

            options.forEach(option => {
                option.hidden = false;
            });

            emptyMessage.hidden = options.length > 0;

            setActive(-1);
        }
    }

    function closeDropdown(restore = true) {

        list.hidden = true;
        input.setAttribute('aria-expanded', 'false');

        setActive(-1);

        if (restore) {

            const selected = options.find(
                option => option.dataset.value === hiddenInput.value
            );

            input.value = selected
                ? selected.textContent.trim()
                : '';
        }
    }

    function filterOptions() {

        const keyword = input.value.trim().toLowerCase();

        let matches = 0;

        options.forEach(option => {

            const text = option.textContent.toLowerCase();
            const value = option.dataset.value.toLowerCase();

            const match =
                text.includes(keyword) ||
                value.includes(keyword);

            option.hidden = !match;

            if (match) {
                matches++;
            }
        });

        emptyMessage.hidden = matches > 0;

        setActive(-1);
    }

    function selectOption(option) {

        hiddenInput.value = option.dataset.value;

        input.value = option.textContent.trim();

        closeDropdown(false);

        form.submit();
    }

    input.addEventListener('focus', function () {

        openDropdown(true);
        input.select();
    });

    input.addEventListener('click', function () {

        openDropdown(true);
        input.select();
    });

    input.addEventListener('input', function () {

        openDropdown();
        filterOptions();
    });

    input.addEventListener('keydown', function (event) {

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {

            event.preventDefault();

            if (list.hidden) {
                openDropdown(true);
            }

            const visible = getVisibleOptions();

            if (visible.length === 0) {
                return;
            }

            const direction = event.key === 'ArrowDown' ? 1 : -1;

            let nextIndex = activeIndex + direction;

            if (nextIndex >= visible.length) {
                nextIndex = 0;
            }

            if (nextIndex < 0) {
                nextIndex = visible.length - 1;
            }

            setActive(nextIndex);
        }

        if (event.key === 'Enter') {

            event.preventDefault();

            if (list.hidden) {
                openDropdown(true);
                return;
            }

            const visible = getVisibleOptions();

            if (visible.length > 0) {
                selectOption(visible[activeIndex >= 0 ? activeIndex : 0]);
            }
        }

        if (event.key === 'Escape' || event.key === 'Tab') {

            closeDropdown(true);
        }
    });

    options.forEach(option => {

        option.tabIndex = -1;

        option.addEventListener('mousedown', function (event) {
            event.preventDefault();
        });

        option.addEventListener('click', function () {
            selectOption(option);
        });
    });

    document.addEventListener('pointerdown', function (event) {

        if (!combo.contains(event.target)) {
            closeDropdown(true);
        }
    });
}

document.addEventListener('DOMContentLoaded', function () {

    document.querySelectorAll('.proposal-combobox').forEach(
        initProposalCombobox
    );
});
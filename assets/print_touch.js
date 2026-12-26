// Phones and tablets print their own link, date and title in the page margin and ignore
// the page-number setting used on laptops. Removing the page margin there leaves no room
// for them; the same space is added back as padding around the content.
(function () {
    const touchDevice = /iPhone|iPad|iPod|Android/i.test(navigator.userAgent)
        || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

    if (!touchDevice) return;

    const style = document.createElement('style');
    style.textContent = '@media print {'
        + '@page { margin: 0 !important; }'
        + '@page examiner-cv { margin: 0 !important; }'
        + 'html { padding: 10mm !important; box-sizing: border-box !important;'
        + ' -webkit-box-decoration-break: clone; box-decoration-break: clone; }'
        + '}';
    document.head.append(style);
})();

/* Session-only search referral. Preserve the landing signal across the public
   guide, comparison and booking pages without a cookie or a visitor ID. */
(() => {
    const key = 'chb-search-referrer';
    try {
        const here = location.origin;
        const ref = document.referrer ? new URL(document.referrer) : null;
        const campaign = [...new URLSearchParams(location.search).keys()].some((name) =>
            /^utm_|^(?:gclid|gclsrc|dclid|msclkid|gbraid|wbraid|fbclid|ttclid|twclid|li_fat_id|srsltid)$/i.test(name),
        );
        const navType = performance.getEntriesByType('navigation')[0]?.type;
        if (campaign) sessionStorage.removeItem(key);
        else if (ref && ref.origin !== here) sessionStorage.setItem(key, ref.hostname);
        else if (!ref && navType !== 'reload' && navType !== 'back_forward') sessionStorage.removeItem(key);
        window.__chbOrganicRef = sessionStorage.getItem(key) || '';
    } catch (e) {}
})();

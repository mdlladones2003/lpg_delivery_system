document.addEventListener('DOMContentLoaded', () => {
    const overlay = document.getElementById('pageTransitionOverlay');
    if (!overlay) return;

    overlay.classList.add('hidden');

    const isInternalLink = (link) => {
        const href = link.getAttribute('href');
        if (!href || href.startsWith('#') || href.startsWith('mailto:') || href.startsWith('tel:') || link.target === '_blank') {
            return false;
        }

        try {
            const url = new URL(href, window.location.href);
            return url.origin === window.location.origin;
        } catch (error) {
            return false;
        }
    };

    document.querySelectorAll('a[href]').forEach((link) => {
        if (!isInternalLink(link)) return;

        link.addEventListener('click', (event) => {
            const href = link.getAttribute('href');
            if (!href) return;

            const url = new URL(href, window.location.href);
            if (url.pathname === window.location.pathname && url.search === window.location.search) {
                return;
            }

            event.preventDefault();
            overlay.classList.remove('hidden');
            overlay.classList.add('visible');

            window.setTimeout(() => {
                window.location.href = url.href;
            }, 500);
        });
    });
});
// The rule of App\Core\Content\SafeHref for the browser (plan-WP-10 decision 40): the server has
// checked every link already; the renderer asks again before it prints one, so that a link which got
// past the server stays plain text. A link is good only when it holds no space, no control or format
// character and no backslash, and is a path of this site, https with a host name, mailto or tel.
const FORBIDDEN = /[\p{C}\p{Z}\\]/u;
const LABEL = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
const HTTPS = new RegExp(
    `^https://${LABEL}(?:\\.${LABEL})+(?::\\d{1,5})?(?:[/?#].*)?$`,
    'i',
);
const MAILTO = /^mailto:[\w.%+-]+@[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,}$/i;
const TEL = /^tel:\+?[0-9-]{3,20}$/i;
const SITE_PATH = /^\/(?!\/)/;
const MAX_LENGTH = 2048;

/** The link as it came, or null when it must not become one. */
export function safeHref(href: string | null | undefined): string | null {
    if (!href || href.length > MAX_LENGTH || FORBIDDEN.test(href)) {
        return null;
    }

    return [SITE_PATH, HTTPS, MAILTO, TEL].some((rule) => rule.test(href))
        ? href
        : null;
}

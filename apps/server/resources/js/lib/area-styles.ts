// The website loads a stylesheet of its own (css/site.css), every other area the whole one (css/app.css). A visit
// inside the app keeps the document, so on the way from the website into another area the whole one is fetched before
// the page shows. The server names it in the head of a website page (views/app.blade.php); where the name is missing,
// the document has the whole one already.
const NAMED = 'meta[name="app-styles"]';

let loading: Promise<void> | undefined;

export function loadStylesOf(page: string): Promise<void> {
    const address = document.querySelector<HTMLMetaElement>(NAMED)?.content;

    if (!address || page.startsWith('website/')) {
        return Promise.resolve();
    }

    loading ??= new Promise((done) => {
        const link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = address;
        link.onload = () => done();
        link.onerror = () => {
            // The page still shows, with the styles there are, and the next visit asks again.
            link.remove();
            loading = undefined;
            done();
        };
        document.head.append(link);
    });

    return loading;
}

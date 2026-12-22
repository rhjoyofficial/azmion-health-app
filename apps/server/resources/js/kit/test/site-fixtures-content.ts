// Fixture props of the website's content pages (home, services, faq, blog, post, legal, CMS page,
// error) for the component tests and the screenshot rounds. Empty in round 1; E1 fills it.
// Key = the page name under pages/website/. A page of the website never gets `sidebar`,
// `sessionTimeout`, `notices`, `stepUp` or `problem` (plan-WP-10 decision 39).
export const siteContentFixtures: Record<string, Record<string, unknown>> = {};

import { test, expect } from '@playwright/test';
import routes from '../../frontend/src/dashboard/routes.json' with { type: 'json' };

/*
 * Every signed-in dashboard page at a phone's width (390 px), with each truncated label
 * filled with a long text as real projects have ("Busia County, Western
 * Region, Kenya"): nothing may reach past the edge of the screen. A container
 * that scrolls sideways on purpose (a wide table) is fine; one that only
 * clips (overflow hidden) is how this bug hides, so it doesn't excuse it.
 */

const IDS = { project: 1, expense: 1 };
const SKIP = /(login|logout|register|password|verify|api|export|download|heartbeat|notifications$|stream|file|preview|thumb|uploaded-files|search\/|presence|webhook|oauth|auth\/|\.json|sanctum|up$|storage|privacy|terms)/;
const pages = [...new Set(Object.values(routes)
    .map((uri) => `/${String(uri).replace(/^\//, '')}`)
    .filter((uri) => !SKIP.test(uri))
    .map((uri) => uri.replace(/\{(\w+)\??\}/g, (m, key) => IDS[key] ?? '{}'))
    .filter((uri) => !uri.includes('{}')))];

test.beforeEach(async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.route(/fonts\.(bunny\.net|googleapis\.com|gstatic\.com)/, (route) => route.abort());
    await page.route('**/presence/heartbeat', (route) => route.fulfill({ json: { online: [], badges: {} } }));
    await page.goto('/login');
    await page.fill('input[type=email]', 'visual@example.com');
    await page.fill('input[type=password]', 'password');
    await Promise.all([page.waitForURL((url) => !url.pathname.startsWith('/login')), page.click('button[type=submit]')]);
});

test('no dashboard page runs off a phone screen', async ({ page }) => {
    test.setTimeout(pages.length * 15_000);
    const problems = [];
    for (const path of pages) {
        for (const activeProject of [null, '1']) {
            await page.evaluate((id) => (id ? localStorage.setItem('najenga.activeProject', id) : localStorage.removeItem('najenga.activeProject')), activeProject);
            const response = await page.goto(path, { waitUntil: 'networkidle' });
            if (!response || response.status() >= 400 || !(response.headers()['content-type'] || '').includes('html')) continue;
            const found = await page.evaluate(() => {
                // The signed-in dashboard only: the public site's pages come from the kit (@okjt/site).
                if (!document.querySelector('.admin-sidebar')) return [];
                // Long words in every truncated label, as real data has.
                document.querySelectorAll('main *').forEach((el) => {
                    if (!el.children.length && getComputedStyle(el).textOverflow === 'ellipsis' && el.textContent.trim()) {
                        el.textContent = `${el.textContent} ${'Westernregionalconstruction'.repeat(3)}`;
                    }
                });
                const width = window.innerWidth;
                const scrollsOnPurpose = (el) => {
                    for (let a = el.parentElement; a && a.tagName !== 'MAIN' && a !== document.body; a = a.parentElement) {
                        const r = a.getBoundingClientRect();
                        if (/(auto|scroll)/.test(getComputedStyle(a).overflowX) && r.right <= width + 1 && r.left >= -1) return true;
                    }
                    return false;
                };
                const out = [];
                document.querySelectorAll('main *').forEach((el) => {
                    const r = el.getBoundingClientRect();
                    if (!r.width || !r.height || getComputedStyle(el).position === 'fixed') return;
                    if (r.right <= width + 1 && r.left >= -1) return;
                    const parent = el.parentElement.getBoundingClientRect();
                    if (parent.right > width + 1 || parent.left < -1) return; // the outermost only
                    if (scrollsOnPurpose(el)) return;
                    out.push(`<${el.tagName.toLowerCase()} class="${String(el.className).slice(0, 80)}"> ${Math.round(r.left)}..${Math.round(r.right)}px`);
                });
                return out.slice(0, 3);
            });
            found.forEach((f) => problems.push(`${path}${activeProject ? '' : ' (all projects)'}: ${f}`));
        }
    }
    expect(problems).toEqual([]);
});

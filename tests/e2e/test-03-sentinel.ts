import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { BrowserContext, Page, Route } from '@playwright/test';

const BUNDLE = /assets\.fundy\.cloud\/fundy-forms\.[a-z]+\.js/;
const OTHER_ASSETS = /assets\.fundy\.cloud\/(?!fundy-forms\.[a-z]+\.js)/;
const SURGE = /\/surge\/api\/v1\/load-failures$/;
const RELAY = /fundy(%2F|\/)v1(%2F|\/)sentinel/;
const MARKER = 'fundy_sentinel:';

const CORS = { 'Access-Control-Allow-Origin': '*' };

type Report = Record<string, any>;

const RENDER_STUB = (state: string) => `
	document.querySelectorAll('.fundraising-form').forEach((el) => {
		const host = el.parentElement;
		host.classList.add('fundy-form-host');
		host.setAttribute('data-fundy-form', el.getAttribute('data-form-id'));
		host.setAttribute('data-fundy-state', '${state}');
		host.attachShadow({ mode: 'open' }).appendChild(el);
	});
	window.Fundy = {};
`;

let formUrl: string;
let plainUrl: string;

/**
 * Serve the page with the sentinel tuned for tests: short deadlines, and
 * automation allowed (Playwright sets navigator.webdriver).
 */
async function tunePage(
	context: BrowserContext,
	url: string,
	headers: Record<string, string> = {},
) {
	await context.route(
		(u) => u.href === url,
		async (route: Route) => {
			const response = await route.fetch();
			const body = (await response.text())
				.replace('"timeout":10000', '"timeout":300')
				.replace('"cap":30000', '"cap":2000')
				.replace('"directTimeout":5000', '"directTimeout":500')
				.replace('"allowAutomation":false', '"allowAutomation":true');

			await route.fulfill({
				response,
				body,
				headers: { ...response.headers(), ...headers },
			});
		},
	);
}

async function routeBundle(
	context: BrowserContext,
	handler: (route: Route) => Promise<void> | void,
) {
	await context.route(OTHER_ASSETS, (route) =>
		route.fulfill({ status: 200, body: '' }),
	);
	await context.route(BUNDLE, handler);
}

function serveBundle(body: string) {
	return (route: Route) =>
		route.fulfill({
			status: 200,
			contentType: 'application/javascript',
			body,
		});
}

/**
 * Record what the sentinel sends. The relay is answered in the browser, so
 * no test traffic reaches a real surge.
 */
async function record(
	context: BrowserContext,
	surge: (route: Route) => Promise<void> | void,
) {
	const sent = { surge: [] as Report[], relay: [] as Report[] };

	await context.route(SURGE, (route) => {
		sent.surge.push(JSON.parse(route.request().postData() || '{}'));
		return surge(route);
	});
	await context.route(RELAY, (route) => {
		sent.relay.push(JSON.parse(route.request().postData() || '{}'));
		return route.fulfill({ status: 202, json: { ok: true } });
	});

	return sent;
}

const surgeAcks = (route: Route) =>
	route.fulfill({ status: 200, headers: CORS, json: { ok: true } });

async function settle(page: Page, ms = 1500) {
	await page.waitForTimeout(ms);
}

test.describe('Load sentinel', () => {
	test.beforeAll(async ({ requestUtils }) => {
		const form = await requestUtils.createPost({
			title: 'Sentinel form',
			content: '[fundy_form id="100"]',
			status: 'publish',
		});
		const plain = await requestUtils.createPost({
			title: 'Sentinel no form',
			content: 'No form here.',
			status: 'publish',
		});
		formUrl = form.link;
		plainUrl = plain.link;
	});

	test.afterAll(async ({ requestUtils }) => {
		await requestUtils.deleteAllPosts();
	});

	test('sends nothing when the form renders', async ({ context, page }) => {
		await tunePage(context, formUrl);
		await routeBundle(context, serveBundle(RENDER_STUB('ready')));
		const sent = await record(context, surgeAcks);

		await page.goto(formUrl);
		await settle(page);

		expect(sent.surge).toHaveLength(0);
		expect(sent.relay).toHaveLength(0);
		expect(
			await page.evaluate(() =>
				Object.keys(sessionStorage).filter((k) =>
					k.startsWith('fundy_sentinel:'),
				),
			),
		).toHaveLength(0);
	});

	test('is not printed on a page without a form', async ({ page }) => {
		const html = await (await page.request.get(plainUrl)).text();

		expect(html).not.toContain(MARKER);
	});

	test('reports a blocked bundle to surge', async ({ context, page }) => {
		await tunePage(context, formUrl);
		await routeBundle(context, (route) => route.abort('blockedbyclient'));
		const sent = await record(context, surgeAcks);

		await page.goto(formUrl);
		await expect.poll(() => sent.surge.length).toBe(1);
		await settle(page, 800);

		const report = sent.surge[0];
		expect(report.reason).toBe('script-error');
		expect(report.level).toBe('error');
		expect(report.form_ids).toEqual([100]);
		expect(report.states).toEqual(['missing']);
		expect(report.path).not.toContain('?');
		expect(report).not.toHaveProperty('direct');
		expect(sent.relay).toHaveLength(0);
	});

	test('falls back to the relay when surge is unreachable', async ({
		context,
		page,
	}) => {
		await tunePage(context, formUrl);
		await routeBundle(context, (route) => route.abort('blockedbyclient'));
		const sent = await record(context, (route) => route.abort('failed'));

		await page.goto(formUrl);
		await expect.poll(() => sent.relay.length).toBe(1);

		expect(sent.relay[0].reason).toBe('script-error');
		expect(sent.relay[0].direct.error).toBe('network');
	});

	test('falls back to the relay when surge times out', async ({
		context,
		page,
	}) => {
		await tunePage(context, formUrl);
		await routeBundle(context, (route) => route.abort('blockedbyclient'));
		const sent = await record(context, () => {});

		await page.goto(formUrl);
		await expect.poll(() => sent.relay.length, { timeout: 5000 }).toBe(1);

		expect(sent.relay[0].direct.error).toBe('timeout');
	});

	test('treats a firewall block page as unreachable', async ({
		context,
		page,
	}) => {
		await tunePage(context, formUrl);
		await routeBundle(context, (route) => route.abort('blockedbyclient'));
		const sent = await record(context, (route) =>
			route.fulfill({
				status: 200,
				contentType: 'text/html',
				body: '<h1>Web Page Blocked</h1>',
			}),
		);

		await page.goto(formUrl);
		await expect.poll(() => sent.relay.length).toBe(1);

		expect(sent.relay[0].direct.error).toBe('network');
	});

	test('does not relay a report surge rejected', async ({
		context,
		page,
	}) => {
		await tunePage(context, formUrl);
		await routeBundle(context, (route) => route.abort('blockedbyclient'));
		const sent = await record(context, (route) =>
			route.fulfill({ status: 400, headers: CORS, json: { ok: false } }),
		);

		await page.goto(formUrl);
		await expect.poll(() => sent.surge.length).toBe(1);
		await settle(page, 1000);

		expect(sent.relay).toHaveLength(0);
	});

	test('reports a CSP block', async ({ context, page }) => {
		await tunePage(context, formUrl, {
			'content-security-policy': "script-src 'self' 'unsafe-inline'",
		});
		await routeBundle(context, serveBundle(RENDER_STUB('ready')));
		const sent = await record(context, surgeAcks);

		await page.goto(formUrl);
		await expect.poll(() => sent.surge.length).toBe(1);

		expect(sent.surge[0].reason).toBe('script-csp');
		expect(sent.surge[0].csp_directive).toMatch(/^script-src/);
	});

	test('reports a bundle that never arrives at the cap', async ({
		context,
		page,
	}) => {
		const stalled: Route[] = [];
		await tunePage(context, formUrl);
		await routeBundle(context, (route) => {
			stalled.push(route);
		});
		const sent = await record(context, surgeAcks);

		await page.goto(formUrl, { waitUntil: 'commit' });
		await expect.poll(() => sent.surge.length, { timeout: 5000 }).toBe(1);

		expect(sent.surge[0].reason).toBe('script-slow');
		expect(sent.surge[0].level).toBe('warning');
		await Promise.all(stalled.map((route) => route.abort()));
	});

	test('reports a bundle that loads but never runs', async ({
		context,
		page,
	}) => {
		await tunePage(context, formUrl);
		await routeBundle(context, serveBundle(''));
		const sent = await record(context, surgeAcks);

		await page.goto(formUrl);
		await expect.poll(() => sent.surge.length).toBe(1);

		expect(sent.surge[0].reason).toBe('script-not-executed');
	});

	test('reports a form whose schema failed', async ({ context, page }) => {
		await tunePage(context, formUrl);
		await routeBundle(context, serveBundle(RENDER_STUB('failed')));
		const sent = await record(context, surgeAcks);

		await page.goto(formUrl);
		await expect.poll(() => sent.surge.length).toBe(1);

		expect(sent.surge[0].reason).toBe('schema-failed');
		expect(sent.surge[0].states).toEqual(['failed']);
	});

	test('reports once per session', async ({ context, page }) => {
		await tunePage(context, formUrl);
		await routeBundle(context, (route) => route.abort('blockedbyclient'));
		const sent = await record(context, surgeAcks);

		await page.goto(formUrl);
		await expect.poll(() => sent.surge.length).toBe(1);
		await page.reload();
		await settle(page);

		expect(sent.surge).toHaveLength(1);
	});
});

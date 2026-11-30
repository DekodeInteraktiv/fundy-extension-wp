/* global __FUNDY_SENTINEL_CONFIG__ */
(() => {
	const c = __FUNDY_SENTINEL_CONFIG__;
	const w = window;
	const d = document;
	const nav = navigator;
	const loc = w.location;
	const t0 = Date.now();
	const WARNINGS = ['script-slow', 'script-rewritten', 'stuck-loading'];
	let scriptError = false;
	let cspDirective = null;
	let timer = 0;

	const matchesSrc = (url) => !!url && url.indexOf(c.src) === 0;

	const onError = (e) => {
		if (e.target && matchesSrc(e.target.src)) {
			scriptError = true;
		}
	};

	// A report may strip a cross-origin blockedURI down to its origin.
	const onViolation = (e) => {
		if (
			/^script-src/.test(e.effectiveDirective) &&
			e.blockedURI &&
			(matchesSrc(e.blockedURI) || c.src.indexOf(e.blockedURI) === 0)
		) {
			cspDirective = e.effectiveDirective;
		}
	};

	const arm = (ms) => {
		clearTimeout(timer);
		timer = setTimeout(check, Math.max(0, ms));
	};

	const onLoad = () => arm(Math.min(c.timeout, t0 + c.cap - Date.now()));

	const onVisible = () => {
		if (!d.hidden) {
			d.removeEventListener('visibilitychange', onVisible);
			check();
		}
	};

	const stop = () => {
		w.removeEventListener('error', onError, true);
		d.removeEventListener('securitypolicyviolation', onViolation);
		w.removeEventListener('load', onLoad);
	};

	const scanScripts = () => {
		const scripts = d.getElementsByTagName('script');
		let rewritten = false;

		for (let i = 0; i < scripts.length; i++) {
			const s = scripts[i];
			const type = (s.getAttribute('type') || '').toLowerCase();
			const runnable =
				!type ||
				type === 'module' ||
				/^(text|application)\/(java|ecma)script$/.test(type);

			if (runnable && matchesSrc(s.src)) {
				return 'script-not-executed';
			}

			for (let j = 0; j < s.attributes.length; j++) {
				if (s.attributes[j].value.indexOf(c.src) > -1) {
					rewritten = true;
				}
			}
		}

		return rewritten ? 'script-rewritten' : 'script-missing';
	};

	const deliver = (report) => {
		const started = Date.now();
		const ctrl = new AbortController();
		const abortTimer = setTimeout(() => ctrl.abort(), c.directTimeout);
		let relayed = false;

		const relay = (error) => {
			clearTimeout(abortTimer);
			if (relayed) {
				return;
			}
			relayed = true;
			report.direct = { error, ms: Date.now() - started };
			fetch(c.relay, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify(report),
				keepalive: true,
				credentials: 'omit',
			}).catch(() => {});
		};

		// A text/plain body keeps this a CORS simple request. Only a readable
		// ack proves surge answered: a firewall block page carries no CORS
		// header, so it rejects like a network error and falls back.
		fetch(c.surge, {
			method: 'POST',
			body: JSON.stringify(report),
			keepalive: true,
			credentials: 'omit',
			signal: ctrl.signal,
		})
			.then((r) => {
				if (r.status >= 500) {
					return relay('http-' + r.status);
				}
				clearTimeout(abortTimer);
				if (r.status < 400) {
					return r.json().then((ack) => {
						if (!ack || ack.ok !== true) {
							relay('bad-ack');
						}
					});
				}
			})
			.catch((e) =>
				relay(e && e.name === 'AbortError' ? 'timeout' : 'network'),
			);
	};

	function check() {
		try {
			run();
		} catch {}
	}

	function run() {
		if (d.hidden) {
			d.addEventListener('visibilitychange', onVisible);
			return;
		}

		stop();

		const ids = [];
		const states = [];
		const nodes = d.querySelectorAll('.fundy-form-host, .fundraising-form');

		for (let i = 0; i < nodes.length; i++) {
			const el = nodes[i];
			const isHost = el.classList.contains('fundy-form-host');

			// A container still in the light DOM was never rendered: the
			// runtime moves it into its host's shadow root.
			if (!isHost && el.closest('.fundy-form-host')) {
				continue;
			}

			ids.push(
				parseInt(
					el.getAttribute(
						isHost ? 'data-fundy-form' : 'data-form-id',
					),
					10,
				) || 0,
			);
			states.push(
				isHost
					? el.getAttribute('data-fundy-state') || 'missing'
					: 'missing',
			);
		}

		if (
			!states.length ||
			states.every((s) => s === 'ready' || s === 'submitting')
		) {
			return;
		}

		let reason = 'stuck-loading';

		if (cspDirective) {
			reason = 'script-csp';
		} else if (scriptError) {
			reason = 'script-error';
		} else if (!w.Fundy) {
			reason =
				d.readyState === 'complete' ? scanScripts() : 'script-slow';
		} else if (states.indexOf('failed') > -1) {
			reason = 'schema-failed';
		}

		if (
			(nav.webdriver && !c.allowAutomation) ||
			nav.onLine === false ||
			Math.random() >= c.sampleRate
		) {
			return;
		}

		try {
			const key = 'fundy_sentinel:' + reason + ':' + loc.pathname;
			if (sessionStorage.getItem(key)) {
				return;
			}
			sessionStorage.setItem(key, '1');
		} catch {}

		const report = {
			v: 1,
			reason,
			level: WARNINGS.indexOf(reason) > -1 ? 'warning' : 'error',
			site: loc.origin,
			path: loc.pathname,
			form_ids: ids.slice(0, 20),
			states: states.slice(0, 20),
			src: c.src,
			csp_directive: cspDirective,
			elapsed_ms: Date.now() - t0,
			ready_state: d.readyState,
			head_load: !!c.headLoad,
			forms_env: c.formsEnv,
			release: c.release,
		};

		const conn = nav.connection;
		if (conn && conn.effectiveType) {
			report.net = { effective_type: conn.effectiveType };
		}

		deliver(report);
	}

	try {
		w.addEventListener('error', onError, true);
		d.addEventListener('securitypolicyviolation', onViolation);

		if (d.readyState === 'complete') {
			onLoad();
		} else {
			arm(c.cap);
			w.addEventListener('load', onLoad);
		}
	} catch {}
})();

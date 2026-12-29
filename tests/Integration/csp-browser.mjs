import assert from 'node:assert/strict';

const origin = 'http://127.0.0.1:8765';
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));

async function eventually(predicate, label) {
    for (let i = 0; i < 100; i++) {
        if (await predicate()) return;
        await delay(150);
    }
    throw new Error(label);
}

let target;
await eventually(async () => {
    try {
        target = (await (await fetch('http://127.0.0.1:9222/json/list')).json())
            .find(item => item.type === 'page');
        return !!target;
    } catch {
        return false;
    }
}, 'Browser debugger did not become available');

const ws = new WebSocket(target.webSocketDebuggerUrl);
await new Promise((resolve, reject) => {
    ws.addEventListener('open', resolve, { once: true });
    ws.addEventListener('error', reject, { once: true });
});

let id = 0;
const pending = new Map();
ws.addEventListener('message', event => {
    const message = JSON.parse(event.data);
    if (pending.has(message.id)) {
        const { resolve, reject } = pending.get(message.id);
        pending.delete(message.id);
        if (message.error) reject(new Error('Browser protocol error'));
        else resolve(message.result);
    }
});
function call(method, params = {}) {
    return new Promise((resolve, reject) => {
        const requestId = ++id;
        pending.set(requestId, { resolve, reject });
        ws.send(JSON.stringify({ id: requestId, method, params }));
    });
}
async function evaluate(expression) {
    const result = await call('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
    if (result.exceptionDetails) throw new Error('Browser evaluation failed');
    return result.result.value;
}
async function visit(path) {
    await call('Page.navigate', { url: origin + path });
    await eventually(() => evaluate('location.pathname === '+JSON.stringify(path)+' && document.readyState === "complete"'), 'Page did not load: '+path);
}
try {
    await call('Page.enable');
    await call('Page.addScriptToEvaluateOnNewDocument', { source: "window.cspViolations = []; document.addEventListener('securitypolicyviolation', e => window.cspViolations.push(e.violatedDirective));" });
    const response = await fetch(origin+'/');
    assert.match(response.headers.get('content-security-policy') || '', /script-src 'self'/);
    await visit('/');
    assert.equal(await evaluate('window.cspViolations.length'), 0);
    await visit('/login');
    assert.equal(await evaluate('window.cspViolations.length'), 0);
    assert.equal(await evaluate('getComputedStyle(document.querySelector(".auth-card")).display !== "" && [...document.styleSheets].some(s => s.href?.includes("/build/"))'), true);
    await evaluate("document.querySelector('#email').value='csp-browser@example.test'; document.querySelector('#password').value='synthetic-browser-password'; document.querySelector('form').requestSubmit()");
    await eventually(() => evaluate('location.pathname === "/dashboard" && document.readyState === "complete"'), 'Synthetic login did not succeed');
    assert.equal(await evaluate('window.cspViolations.length'), 0);
    await visit('/teaching-assignments/create');
    assert.equal(await evaluate('document.querySelector("#subject_id").disabled'), true);
    await evaluate("const c=document.querySelector('#academic_class_id'); c.value=c.options[1].value; c.dispatchEvent(new Event('change'));");
    assert.equal(await evaluate('!document.querySelector("#subject_id").disabled && [...document.querySelector("#subject_id").options].some(o => o.dataset.classId && !o.disabled)'), true);
    assert.equal(await evaluate('window.cspViolations.length'), 0);
    await visit('/teaching-assignments');
    assert.equal(await evaluate("window.confirm=()=>false; !document.querySelector('form[data-confirm]').dispatchEvent(new Event('submit',{cancelable:true}))"), true);
    assert.equal(await evaluate('window.cspViolations.length'), 0);
    await visit('/reports/attendance');
    assert.equal(await evaluate("window.print=()=>window.printed=true; document.querySelector('[data-print]').click(); window.printed"), true);
    assert.equal(await evaluate('window.cspViolations.length'), 0);
    await visit('/reports/exports');
    await eventually(() => evaluate("performance.getEntriesByType('resource').some(r=>r.initiatorType==='fetch' && r.name.includes('/reports/exports/'))"), 'Export polling did not request status');
    assert.equal(await evaluate('window.cspViolations.length'), 0);
    await evaluate("const s=document.createElement('script'); s.textContent='window.inlineExecuted=true'; document.body.append(s); const b=document.createElement('button'); b.setAttribute('onclick','window.handlerExecuted=true'); document.body.append(b); b.click();");
    await eventually(() => evaluate('window.cspViolations.length >= 2'), 'Browser did not report blocked inline execution');
    assert.equal(await evaluate('Boolean(window.inlineExecuted || window.handlerExecuted)'), false);
    console.log('PASS: enforced browser login, assets, subject filtering, confirmations, printing, polling, and blocked inline execution.');
} finally {
    ws.close();
}

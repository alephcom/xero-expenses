import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import { test } from 'node:test';
import worker from '../src/index.js';

const address = 'abcdefghijklmnopqrstuvwxyz@in.example.com';

function environment() {
    const objects = new Map();
    const sent = [];

    return {
        objects,
        sent,
        INTAKE_DOMAIN: 'in.example.com',
        APP_WEBHOOK_URL: 'https://app.example.com/webhooks/inbound-email',
        INBOUND_EMAIL_SECRET: 'secret',
        QUEUE: { send: async (body) => sent.push(body) },
        MAIL: {
            put: async (key, body, options) => objects.set(key, { body, customMetadata: options.customMetadata, uploaded: new Date() }),
            get: async (key) => {
                const object = objects.get(key);

                return object ? { customMetadata: object.customMetadata, arrayBuffer: async () => object.body } : null;
            },
            delete: async (key) => objects.delete(key),
            list: async () => ({ objects: [...objects].map(([key, o]) => ({ key, uploaded: o.uploaded })), truncated: false }),
        },
    };
}

function incoming(to) {
    return { to, from: 'sender@example.com', raw: new Response('Subject: hi\r\n\r\nbody').body, setReject(reason) { this.rejected = reason; } };
}

function queued(key) {
    return { body: { key }, attempts: 2, ack() { this.acked = true; }, retry(options) { this.retried = options; } };
}

test('stores and queues mail for an intake address', async () => {
    const env = environment();

    await worker.email(incoming(address), env);

    assert.equal(env.objects.size, 1);
    assert.equal(env.sent[0].key, [...env.objects.keys()][0]);
});

test('rejects other recipients', async () => {
    const env = environment();
    const message = incoming('info@in.example.com');

    await worker.email(message, env);

    assert.equal(message.rejected, 'Unknown address');
    assert.equal(env.objects.size, 0);
});

test('a storage failure is not swallowed', async () => {
    const env = environment();
    env.MAIL.put = async () => { throw new Error('R2 down'); };

    await assert.rejects(worker.email(incoming(address), env), /R2 down/);
});

test('signs the delivery and moves the message once accepted', async (t) => {
    const env = environment();
    await worker.email(incoming(address), env);
    const { key } = env.sent[0];
    let request;
    t.mock.method(globalThis, 'fetch', async (url, options) => { request = options; return new Response('ok'); });
    const item = queued(key);

    await worker.queue({ messages: [item] }, env);

    const h = request.headers;
    const hash = createHmac('sha256', 'secret').update([
        h['X-Inbound-Timestamp'], key, 'sender@example.com', address,
        (await import('node:crypto')).createHash('sha256').update(Buffer.from(request.body)).digest('hex'),
    ].join('\n')).digest('hex');
    assert.equal(h['X-Inbound-Signature'], hash);
    assert.ok(item.acked);
    assert.deepEqual([...env.objects.keys()], [key.replace('pending/', 'delivered/')]);
});

test('keeps the message and retries when the app fails', async (t) => {
    const env = environment();
    await worker.email(incoming(address), env);
    t.mock.method(globalThis, 'fetch', async () => new Response('no', { status: 503 }));
    t.mock.method(console, 'error', () => {});
    const item = queued(env.sent[0].key);

    await worker.queue({ messages: [item] }, env);

    assert.deepEqual(item.retried, { delaySeconds: 120 });
    assert.ok(env.objects.has(env.sent[0].key));
});

test('the sweeper re-queues only old pending mail', async () => {
    const env = environment();
    env.objects.set('pending/old.eml', { uploaded: new Date(Date.now() - 7 * 3600 * 1000) });
    env.objects.set('pending/new.eml', { uploaded: new Date() });

    await worker.scheduled({}, env);

    assert.deepEqual(env.sent, [{ key: 'pending/old.eml' }]);
});

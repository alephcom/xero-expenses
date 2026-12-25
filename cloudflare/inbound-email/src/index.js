// Receives mail for the intake addresses, keeps each raw message in R2 and posts it to the app.
// It deliberately does not parse MIME: the app does that.

const INTAKE_ADDRESS = /^[a-z0-9]{26}$/;
const STALE_MS = 6 * 60 * 60 * 1000;

export default {
    async email(message, env) {
        const [local, domain] = message.to.toLowerCase().split('@');

        if (domain !== env.INTAKE_DOMAIN || !INTAKE_ADDRESS.test(local)) {
            message.setReject('Unknown address');
            return;
        }

        // Errors are left to propagate, so the sending server is told to try again.
        const key = `pending/${crypto.randomUUID()}.eml`;
        await env.MAIL.put(key, await new Response(message.raw).arrayBuffer(), {
            customMetadata: { from: message.from, to: message.to },
        });
        await env.QUEUE.send({ key });
    },

    async queue(batch, env) {
        for (const item of batch.messages) {
            try {
                await deliver(item.body.key, env);
                item.ack();
            } catch (error) {
                console.error('Delivery failed', item.body.key, error.message);
                item.retry({ delaySeconds: Math.min(60 * 2 ** (item.attempts - 1), 3600) });
            }
        }
    },

    // Puts back anything the queue gave up on, so mail survives a long outage of the app.
    async scheduled(event, env) {
        let cursor;

        do {
            const page = await env.MAIL.list({ prefix: 'pending/', cursor });

            for (const object of page.objects) {
                if (Date.now() - object.uploaded.getTime() > STALE_MS) {
                    await env.QUEUE.send({ key: object.key });
                }
            }

            cursor = page.truncated ? page.cursor : undefined;
        } while (cursor);
    },
};

export async function deliver(key, env) {
    const object = await env.MAIL.get(key);

    // Already delivered and moved.
    if (object === null) {
        return;
    }

    const body = await object.arrayBuffer();
    const { from = '', to = '' } = object.customMetadata ?? {};
    const timestamp = String(Math.floor(Date.now() / 1000));
    const fromHeader = headerSafe(from);
    const toHeader = headerSafe(to);

    const response = await fetch(env.APP_WEBHOOK_URL, {
        method: 'POST',
        redirect: 'manual',
        headers: {
            'Content-Type': 'message/rfc822',
            'X-Inbound-Timestamp': timestamp,
            'X-Inbound-Key': key,
            'X-Inbound-From': fromHeader,
            'X-Inbound-To': toHeader,
            'X-Inbound-Signature': await sign(env.INBOUND_EMAIL_SECRET, [timestamp, key, fromHeader, toHeader, await sha256(body)].join('\n')),
        },
        body,
    });

    if (!response.ok) {
        throw new Error(`The app answered ${response.status}`);
    }

    await env.MAIL.put(key.replace(/^pending\//, 'delivered/'), body, { customMetadata: { from, to } });
    await env.MAIL.delete(key);
}

// Headers carry visible ASCII only.
function headerSafe(value) {
    return value.replace(/[^\x21-\x7e]/g, '');
}

async function sha256(data) {
    return hex(await crypto.subtle.digest('SHA-256', data));
}

export async function sign(secret, text) {
    const encoder = new TextEncoder();
    const key = await crypto.subtle.importKey('raw', encoder.encode(secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);

    return hex(await crypto.subtle.sign('HMAC', key, encoder.encode(text)));
}

function hex(buffer) {
    return [...new Uint8Array(buffer)].map((byte) => byte.toString(16).padStart(2, '0')).join('');
}

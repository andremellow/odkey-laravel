{{--
    <x-odkey::devices />  — the signed-in person's phones: link one (QR), see the check code, remove one.
    Plain HTML and a small script, so it works with or without Livewire. Style it with the classes below.
--}}
@php($prefix = '/'.trim(config('odkey.routes.prefix'), '/'))
<div class="odkey-devices" data-odkey-devices data-prefix="{{ $prefix }}" data-csrf="{{ csrf_token() }}">
    <ul class="odkey-devices__list" data-list></ul>
    <p class="odkey-devices__empty" data-empty hidden>{{ __('No phone linked yet. Sensitive actions will ask the phone you link here.') }}</p>

    <div class="odkey-devices__link" data-link hidden>
        <p>{{ __('Open odkey on your phone, go to Settings › Link an app, and scan this code.') }}</p>
        <div class="odkey-devices__qr" data-qr></div>
        <p class="odkey-devices__hint" data-hint></p>
    </div>

    <p class="odkey-devices__status" data-status role="status"></p>

    <button type="button" class="odkey-devices__button" data-start>{{ __('Link a phone') }}</button>
</div>

@once
<script>
(() => {
    const t = {
        approveLink: @json(__('Approve on your linked phone to add another one…')),
        approveRemove: @json(__('Approve on your phone to remove it…')),
        denied: @json(__('Denied on the phone.')),
        linked: @json(__('Linked. Check that the phone shows the same code:')),
        phone: @json(__('Phone')),
        expired: @json(__('The code expired. Try again.')),
        remove: @json(__('Remove')),
        check: @json(__('check code')),
        preparing: @json(__('Preparing your access. This takes a few seconds…')),
        failed: @json(__('Something went wrong. Try again.')),
    };

    const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

    function setup(root) {
        if (root.dataset.ready) return;
        root.dataset.ready = '1';
        const prefix = root.dataset.prefix;
        const $ = (s) => root.querySelector(s);
        const call = (method, path) => fetch(prefix + path, {
            method, credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf, 'X-Requested-With': 'XMLHttpRequest' },
        });
        const status = (text) => { $('[data-status]').textContent = text || ''; };

        // Waits for an approval the phone has to give; true when approved.
        async function waitFor(approval, text) {
            status(text);
            for (;;) {
                await sleep(2000);
                const res = await call('GET', '/approvals/' + approval.id);
                const a = await res.json();
                if (a.status === 'approved' || a.status === 'consumed') { status(''); return true; }
                if (a.status !== 'pending') { status(t.denied); return false; }
            }
        }

        // True once the person can link; otherwise says why not. Gives up after a minute.
        async function waitUntilReady(answer) {
            for (let i = 0; i < 30 && answer.reason === 'pending'; i++) {
                status(t.preparing);
                await sleep(2000);
                answer = await (await call('GET', '/person')).json();
                if (answer.ready) { status(''); return true; }
            }
            status(answer.message || (answer.error === 'odkey_approval_denied' ? t.denied : t.failed));
            return false;
        }

        async function list() {
            const res = await call('GET', '/devices');
            const { devices } = await res.json();
            const ul = $('[data-list]');
            ul.innerHTML = '';
            $('[data-empty]').hidden = devices.length > 0;
            for (const d of devices) {
                const li = document.createElement('li');
                li.className = 'odkey-devices__item';
                li.textContent = (d.name || t.phone) + ' · ' + t.check + ' ' + d.short_code + ' ';
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'odkey-devices__remove';
                button.textContent = t.remove;
                button.onclick = () => remove(d.id);
                li.append(button);
                ul.append(li);
            }
        }

        async function remove(id) {
            for (;;) {
                const res = await call('DELETE', '/devices/' + id);
                if (res.status === 428) {
                    if (!(await waitFor((await res.json()).approval, t.approveRemove))) return;
                    continue;
                }
                if (!res.ok) { status(t.failed); return; }
                return list();
            }
        }

        async function start() {
            $('[data-start]').disabled = true;
            try {
                let session;
                for (;;) {
                    const res = await call('POST', '/links');
                    if (res.status === 428) {
                        if (!(await waitFor((await res.json()).approval, t.approveLink))) return;
                        continue;
                    }
                    if (res.status === 403) {
                        // An app in the ODKey Control Center: the relay may still be learning about this person.
                        if (!(await waitUntilReady(await res.json()))) return;
                        continue;
                    }
                    if (!res.ok) { status(t.failed); return; }
                    session = await res.json();
                    break;
                }
                $('[data-link]').hidden = false;
                $('[data-qr]').innerHTML = session.svg;
                $('[data-hint]').textContent = session.url;
                const until = Date.parse(session.expires_at);
                while (Date.now() < until) {
                    await sleep(2000);
                    const res = await call('GET', '/links/' + encodeURIComponent(session.code));
                    if (!res.ok) continue;
                    const result = await res.json();
                    if (result.linked) {
                        $('[data-link]').hidden = true;
                        status(t.linked + ' ' + result.device.short_code);
                        return list();
                    }
                }
                $('[data-link]').hidden = true;
                status(t.expired);
            } finally {
                $('[data-start]').disabled = false;
            }
        }

        $('[data-start]').onclick = start;
        list();
    }

    const boot = () => document.querySelectorAll('[data-odkey-devices]').forEach(setup);
    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', boot) : boot();
    document.addEventListener('livewire:navigated', boot);
})();
</script>
@endonce

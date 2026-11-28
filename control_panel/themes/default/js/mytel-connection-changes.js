/* A short, in-memory history of observed changes for this open workspace. */
(function (root) {
    'use strict';

    const limit = 20;

    function routes(phone) {
        if (!Array.isArray(phone.contacts) || (phone.ip_source === 'sip-peer' && !phone.contacts.length))
            return phone.ip ? [String(phone.ip)] : [];
        const entries = phone.contacts.filter(contact => contact && typeof contact.address === 'string')
            .map(contact => {
                const host = contact.address;
                if (!contact.port) return host;
                return (host.includes(':') ? '[' + host + ']' : host) + ':' + contact.port;
            });
        return Array.from(new Set(entries)).sort();
    }

    class ConnectionChanges {
        constructor() {
            this.previous = new Map();
            this.events = [];
        }

        interrupt() {
            this.previous.clear();
        }

        observe(snapshot) {
            if (!snapshot || !snapshot.snapshot || snapshot.error || !Array.isArray(snapshot.pbxchanges)) return false;
            const next = new Map();
            const observed = [];
            for (const phone of snapshot.pbxchanges) {
                if (phone.objtype !== 'phones' || !phone.channel || typeof phone.registered !== 'boolean') continue;
                if (phone.contacts_known === false || phone.registration_known === false) continue;
                const addresses = routes(phone);
                const prior = this.previous.get(phone.channel);
                next.set(phone.channel, {online: phone.registered, addresses});
                if (!prior) continue;
                let kind;
                if (phone.registered !== prior.online) kind = phone.registered ? 'online' : 'offline';
                else if (phone.registered &&
                    JSON.stringify(addresses) !== JSON.stringify(prior.addresses)) kind = 'address';
                if (kind) observed.push({
                    extension: String(phone.extension), kind,
                    observedAt: snapshot.timestamp ? snapshot.timestamp * 1000 : Date.now(),
                    before: prior.addresses, after: addresses
                });
            }
            this.previous = next;
            if (!observed.length) return false;
            this.events = observed.concat(this.events).slice(0, limit);
            return true;
        }
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {ConnectionChanges};
        return;
    }
    const history = new ConnectionChanges();
    let lastHost;

    function render(host) {
        const list = host.querySelector('[data-change-list]');
        const count = host.querySelector('[data-change-count]');
        if (!list || !count) return;
        const fa = !!host.closest('[data-language="fa"]');
        const labels = fa ? {online:'آنلاین شد', offline:'آفلاین شد', address:'تغییر نشانی'} :
            {online:'Online', offline:'Offline', address:'Address changed'};
        count.textContent = String(history.events.length);
        const fragment = document.createDocumentFragment();
        for (const event of history.events) {
            const item = document.createElement('li');
            const time = document.createElement('time');
            const date = new Date(event.observedAt);
            time.dateTime = date.toISOString();
            time.textContent = date.toLocaleTimeString(fa ? 'fa-IR' : 'en-GB');
            item.append(time, ' · ', event.extension, ' · ', labels[event.kind]);
            if (event.kind === 'address') {
                const path = document.createElement('bdi');
                path.dir = 'ltr';
                path.textContent = (event.before.join(', ') || '—') + ' → ' + (event.after.join(', ') || '—');
                item.append(' · ', path);
            }
            fragment.appendChild(item);
        }
        list.replaceChildren(fragment);
    }
    root.addEventListener('mytel:connection', event => {
        if (event.detail && ['disconnected', 'permission'].includes(event.detail.state)) history.interrupt();
    });
    root.addEventListener('mytel:snapshot', event => {
        const changed = history.observe(event.detail);
        const host = document.querySelector('#controlPanelApplication [data-connection-changes]');
        if (host && (changed || host !== lastHost)) render(host);
        lastHost = host;
    });
}(typeof window === 'undefined' ? globalThis : window));

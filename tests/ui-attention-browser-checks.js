/* Loopback synthetic fixture only; no production actions or backend writes. */
async () => {
    const target=new URL(location.href);
    if(!['localhost','127.0.0.1'].includes(target.hostname) || target.pathname!=='/artifacts/ui/preview.html' || !Array.isArray(window.fixtureActionLog) || !window.var_init || var_init.CSRF_TOKEN!=='synthetic-fixture-only')throw new Error('Attention tests require the local synthetic fixture.');
    const checks=[];const assert=(ok,label)=>{if(!ok)throw new Error(label);checks.push(label);};
    const pause=ms=>new Promise(resolve=>setTimeout(resolve,ms));await pause(1100);
    assert(document.querySelectorAll('.mytel-metrics .mytel-metric').length===4,'Attention board reuses four concise tiles');
    assert(document.querySelector('[data-attention-count=ringing]').textContent==='1' && document.querySelector('[data-longest-wait]').textContent.includes('00:35'),'Ringing and longest known queue wait are derived from actual fixture data');
    document.querySelector('[data-attention=ringing]').click();
    assert(document.querySelector('#mytel-call-state').value==='ringing' && document.querySelectorAll('[data-live-call-rows] tr').length===1,'Ringing tile drills into ringing calls and resets conflicting filters');
    document.querySelector('[data-attention=waiting]').click();assert(document.activeElement.id==='mytel-queues-title','Waiting tile drills into the actual queues and caller details');
    document.querySelector('[data-attention=offline]').click();assert(document.querySelectorAll('.ExtensionStyle:not([hidden])').length===2 && document.querySelector('[data-filter=offline]').getAttribute('aria-pressed')==='true','Offline tile opens the directory with the matching filter');
    document.querySelector('[data-attention=online]').click();assert(document.querySelectorAll('.ExtensionStyle:not([hidden])').length===6,'Online tile opens known registered extensions');
    document.querySelector('[data-filter=all]').click();const field=document.querySelector('#mytel-search');field.value='2001:db8::6';field.dispatchEvent(new Event('input',{bubbles:true}));assert(document.querySelectorAll('.ExtensionStyle:not([hidden])').length===1 && !document.querySelector('.ExtensionStyle[data-idattr="PJSIP/206"]').hidden,'Directory can find an IPv6 address in a multi-contact endpoint');field.value='';field.dispatchEvent(new Event('input',{bubbles:true}));
    const queue=debug_root.queues[0],originalWait=queue.callers.map(caller=>caller.Wait);queue.callers.forEach(caller=>delete caller.Wait);debug_root.queues.push({extension:'601',callers:[]});fixtureSnapshot();await pause(80);
    assert(document.querySelector('[data-longest-wait]').textContent==='Wait time not reported','An empty queue cannot turn unknown waiting times into a fabricated zero');queue.callers.forEach((caller,index)=>caller.Wait=originalWait[index]);debug_root.queues.pop();
    const phone=debug_root.extensions[0];const before=phone.contacts[0].address;phone.contacts[0].address='192.0.2.101';phone.ip='192.0.2.101';phone.contact_ips=['192.0.2.101'];fixtureSnapshot();await pause(100);
    assert(Number(document.querySelector('[data-change-count]').textContent)>=1 && document.querySelector('[data-change-list]').textContent.includes(before) && document.querySelector('[data-change-list]').textContent.includes('192.0.2.101'),'Full synthetic snapshots drive real session-only Connection changes rendering');
    const changeHost=document.querySelector('[data-connection-changes]');assert(!changeHost.open,'Connection changes starts collapsed');
    const oldKnown=phone.registration_known;phone.registration_known=false;fixtureSnapshot();await pause(100);document.querySelector('[data-attention=offline]').click();assert(document.querySelectorAll('.ExtensionStyle:not([hidden])').length===2,'Unknown binding state does not inflate the offline board or filter');document.querySelector('[data-filter=unknown]').click();assert(document.querySelectorAll('.ExtensionStyle:not([hidden])').length===1,'Unknown state has its own precise directory filter');phone.registration_known=oldKnown;fixtureSnapshot();document.querySelector('[data-filter=all]').click();
    assert(fixtureActionLog.length===0,'Attention and address drill-down send no PBX mutation requests');
    assert(document.documentElement.scrollWidth<=innerWidth,'Attention board and directory fit the current viewport');
    return {passed:checks.length,checks,viewport:[innerWidth,innerHeight]};
}

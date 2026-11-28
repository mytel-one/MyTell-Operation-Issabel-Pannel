"""Render the actual Ember templates/controller against an isolated mock PBX."""
from pathlib import Path
import json
import time

ROOT = Path(__file__).resolve().parents[1]
panel = (ROOT / 'control_panel_en/themes/default/panel.tpl').read_text(encoding='utf-8')
panels = {'Extension':'Main directory', 'Queues':'Queues', 'Conferences':'Conferences',
          'Parkinglots':'Parking', 'TrunksSIP':'IP trunks', 'Trunks':'DAHDI'}
panels.update({f'Area{i}':f'Team {i}' for i in range(1,10)})
init = {'CSRF_TOKEN':'synthetic-fixture-only','OPERATOR_KEY':'endpoint-fixture',
        'OPERATOR_ACCESS':{},'OPERATOR_TOOLS':[], 'ESTADO_CLIENTE_HASH':'fixture',
        'ESTADO_PANELES':{key:{'name':key,'description':label,'height':None,'width':None,'content':[]}
                         for key,label in panels.items()},'TIMESTAMP_START':int(time.time())}
panel = panel.replace('{literal}','').replace('{/literal}','').replace('{$module_name}','control_panel')
panel = panel.replace('{$ARRLANG_MAIN}','{}').replace('{$VAR_INIT}',json.dumps(init))
bootstrap = '''
window.fixtureActionLog=[];
window.endpointFixtureRecords=[{objtype:'phones',changetype:'create',channel:'PJSIP/201',tech:'PJSIP',extension:'201',description:'Reception',current_area:'Extension',registered:true,registration_known:true,ip:'192.0.2.10',ip_source:'pjsip-contact-uri',contact_count:1,contact_ips:['192.0.2.10'],contacts_known:true,contact_details_known:true,reachability:true,selected_contact_id:'contact-one',transport:'UDP',NewMessages:0,active:[],contacts:[{id:'contact-one',address:'192.0.2.10',port:5060,transport:'UDP',address_source:'contact-uri',via_address:'198.51.100.10',via_port:42000,status:'Reachable',reachable:true,expires_at:null,permanent:false,roundtrip_ms:3.5}]}];
function endpointFixtureSnapshot(){return JSON.parse(JSON.stringify({snapshot:true,timestamp:Date.now()/1000,generated_at:Date.now()/1000,pbxchanges:endpointFixtureRecords,live_calls:[],parking_lots:[],parked_calls:[],parking_status_known:true}));}
jQuery.ui={draggable:{prototype:{_mouseCapture:function(){return true;}}}};
['sortable','resizable','draggable','droppable'].forEach(function(name){jQuery.fn[name]=function(option,key,value){return this.each(function(){var element=jQuery(this);if(option==='destroy')element.removeClass('ui-'+name);else{element.addClass('ui-'+name);if(option==='option'&&key==='disabled')element.toggleClass('ui-'+name+'-disabled',!!value);}});};});
jQuery.ajax=function(options){var deferred=jQuery.Deferred();var request=deferred.promise();request.abort=function(){deferred.reject({status:0},'abort');};setTimeout(function(){if(options.data&&options.data.action==='pbxSnapshot')deferred.resolve(endpointFixtureSnapshot());else{fixtureActionLog.push(options.data||{});deferred.reject({status:403},'error');}},10);return request;};
window.endpointFixtureRefresh=function(){var current=window.debug_root;if(!current)return;clearTimeout(current.reconnectTimer);if(!current.longPoll)current.pbxStatus();};
'''
head = '''<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>MyTel actual Ember endpoint regression fixture</title><link rel="icon" href="data:,"><style>body{padding:20px;background:#e9eef5;margin:0}#fixture-notice{font:12px/1.6 Arial;color:#28445f;margin:0 0 12px}@media(max-width:650px){body{padding:8px}}</style><script src="/control_panel_en/themes/default/js/jquery-1.8.3.min.js"></script><script src="/control_panel_en/themes/default/js/handlebars-1.3.0.js"></script><script src="/control_panel_en/themes/default/js/ember-1.5.1.min.js"></script>'''
head += '<script>'+bootstrap+'</script><script src="/control_panel_en/themes/default/js/jquery.faq.js"></script><script src="/control_panel_en/themes/default/js/javascript.js?v=2.2.0"></script>'
output = head+'<p id="fixture-notice">SYNTHETIC ENDPOINT DATA · ACTUAL EMBER CONTROLLER · NO LIVE PBX / MUTATIONS</p>'+panel+'</html>'
directory=ROOT/'artifacts/ui'
directory.mkdir(parents=True,exist_ok=True)
(directory/'endpoint-preview.html').write_text(output,encoding='utf-8')
print(directory/'endpoint-preview.html')

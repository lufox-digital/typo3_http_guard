// SPDX-License-Identifier: MIT
import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {DE,translate} from '../../.Build/pages/i18n.mjs';
import {evaluate} from '../../.Build/pages/engine.mjs';
import {CASES,PRESETS} from '../../.Build/pages/cases.mjs';
test('German covers scenario labels and every decision explanation',()=>{
 for(const p of PRESETS)for(const text of [p.name,p.hint])assert.ok(text in DE,text);
 for(const c of CASES){
  if(c.group!=='Repository')assert.ok(c.name in DE,c.name);
  const r=evaluate(c.input);
  for(const text of [r.title,r.detail,...r.addresses.map(a=>a.reason)])assert.notEqual(translate(text,'de'),text,text);
 }
});
test('English and machine identifiers remain stable',()=>{
 for(const [source] of Object.entries(DE))assert.equal(translate(source,'en'),source);
 for(const value of ['PUBLIC_ALLOW','10.23.4.12/32','https://erp.internal.example:8443','ADDR-001-first','::ffff:7f00:1'])assert.equal(translate(value,'de'),value);
});
test('Rendered target values do not get translated',()=>{
 assert.equal(translate('IPv4-mapped IPv6 → 192.168.1.10','de'),'Eingebettetes IPv4 → 192.168.1.10');
 assert.equal(translate('Operator deny 10.0.0.0/8 takes precedence over all grants.','de'),'Die betreiberweite Sperre 10.0.0.0/8 hat Vorrang vor allen Freigaben.');
});
test('Every static English text node has a German translation or an explicit identifier exemption',()=>{
 const html=readFileSync(new URL('../../.Build/pages/index.html',import.meta.url),'utf8');
 const literal=/^(?:\d+|→|DE|EN|GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS|CONNECT|HTTP \/ HTTPS|IPv4|IPv6|IPv4 \+ IPv6|A \+ AAAA|10\.23\.4\.12\/32|2000::\/3|::ffff:192\.168\.1\.1|netresearch\/nr-http-guard|nr-http-guard|Lufox Digital GmbH|GitHub ↗)$/;
 const texts=[...html.matchAll(/>([^<>]+)</g)].map(m=>m[1].trim()).filter(Boolean);
 for(const text of texts)assert.ok(text in DE||translate(text,'de')!==text||literal.test(text),'Missing static German text: '+text);
});
test('Every view has a page title in both languages and a link that opens it',()=>{
 const html=readFileSync(new URL('../../.Build/pages/index.html',import.meta.url),'utf8');
 const app=readFileSync(new URL('../../.Build/pages/app.mjs',import.meta.url),'utf8');
 const views=[...app.match(/const VIEWS=\{(.+)\};/)[1].matchAll(/(\w+):'([^']+)'/g)];
 assert.deepEqual(views.map(v=>v[1]),['explorer','atlas','validation','model']);
 for(const [,view,title] of views){
  assert.ok(html.includes(`<a href="#${view}" data-view="${view}"`),view);
  assert.ok(html.includes(`id="${view}-view"`),view);
  assert.equal(translate(title+' · HTTP Guard for TYPO3','de'),DE[title]+' · HTTP Guard für TYPO3');
 }
 assert.ok(html.includes(`<title>${views[0][2]} · HTTP Guard for TYPO3</title>`));
});
test('The page follows the address also when only its language differs',()=>{
 const app=readFileSync(new URL('../../.Build/pages/app.mjs',import.meta.url),'utf8');
 assert.match(app,/addEventListener\('popstate',\(\)=>\{\n followAddress\(\);/);
 assert.doesNotMatch(app,/addEventListener\('hashchange'/);
});
test('Counted texts use the singular for one',()=>{
 assert.equal(translate('1 operator deny rule · public client','de'),'1 betreiberweite Sperrregel · öffentlicher Client');
 assert.equal(translate('0 operator deny rules · bound endpoint','de'),'0 betreiberweite Sperrregeln · gebundener Endpunkt');
 assert.equal(translate('1 candidate · DNS not needed','de'),'1 Adresse · kein DNS nötig');
 assert.equal(translate('2 candidates · entered answers; no lookup performed','de'),'2 Adressen · eingegebene Antworten; keine Auflösung');
 const details=evaluate({...CASES[0].input,deniedCidrs:'8.8.8.0/24'}).trace.map(t=>t.detail);
 assert.ok(details.some(d=>d.startsWith('1 operator deny rule · ')),details.join(' | '));
});
test('No module assembles markup from strings',()=>{
 for(const name of ['app','cases','dom','engine','i18n','scenario']){
  const source=readFileSync(new URL('../../.Build/pages/'+name+'.mjs',import.meta.url),'utf8');
  assert.doesNotMatch(source,/innerHTML|outerHTML|insertAdjacentHTML|document\.write|DOMParser|createContextualFragment/,name);
 }
});
test('Public artifact contains only local application assets and prohibits target connections',()=>{
 const html=readFileSync(new URL('../../.Build/pages/index.html',import.meta.url),'utf8');
 assert.match(html,/connect-src 'none'/);
 assert.ok(!html.includes('Private workspace'));
 assert.match(html,/data-language="de"/);assert.match(html,/data-language="en"/);
 for(const m of html.matchAll(/(?:src|href)="([^"]+)"/g))if(!m[1].startsWith('https:')&&!m[1].startsWith('#'))assert.ok(m[1].startsWith('./'),m[1]);
});

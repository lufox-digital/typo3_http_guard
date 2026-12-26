// SPDX-License-Identifier: MIT
// SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
import {evaluate,normalize,RANGES,REVISION} from './engine.mjs';
import {DEFAULTS,PRESETS,CASES,scenario,validateCases} from './cases.mjs';
import {CORPUS} from './corpus.mjs';
import {element} from './dom.mjs';
import {createTranslator,translate} from './i18n.mjs';
import {INPUT_KEYS as keys,parseScenario} from './scenario.mjs';

/** The views and their page titles. The address of a view is its key as the URL fragment. */
const VIEWS={explorer:'SSRF policy explorer',atlas:'Address atlas',validation:'Validation',model:'Policy model'};
const PRODUCT='HTTP Guard for TYPO3';

const $=id=>document.getElementById(id);
const preferred=new URL(location.href).searchParams.get('lang');
const translator=createTranslator(document,preferred==='de'||preferred!=='en'&&navigator.language.startsWith('de')?'de':'en');
let current,rendered='',validation=[],toastTimer,languageChosen=false;

function read(){
 const input=Object.fromEntries(keys.map(k=>[k,$(k).value]));
 input.bound=$('endpoint-client').checked;
 input.allowLoopback=$('allowLoopback').checked;
 return input;
}
function apply(input){
 const s={...DEFAULTS,...input};
 keys.forEach(k=>$(k).value=String(s[k]??''));
 $('endpoint-client').checked=!!s.bound;
 $('public-client').checked=!s.bound;
 $('allowLoopback').checked=!!s.allowLoopback;
 update();
}

function render(){
 // The manual exists in both languages.
 document.querySelectorAll('a[data-manual]').forEach(a=>{a.href=a.href.replace(/\/(?:de-de|en-us)\//,translator.language==='de'?'/de-de/':'/en-us/');});
 translator.render();
}
function showView(view){
 document.querySelectorAll('.view').forEach(el=>el.hidden=el.id!==view+'-view');
 document.querySelectorAll('[data-view]').forEach(link=>{
  const selected=link.dataset.view===view;
  link.classList.toggle('selected',selected);
  if(selected)link.setAttribute('aria-current','page');else link.removeAttribute('aria-current');
 });
 document.title=VIEWS[view]+' · '+PRODUCT;
 if(view==='validation')runValidation();
 render();
}
function openView(view){
 if(location.hash!=='#'+view)location.hash=view;
 showView(view);
}
/** Shows the view of the address; another fragment, such as that of the skip link, keeps the current one. */
function followAddress(){
 const view=location.hash.slice(1);
 if(view===''||Object.hasOwn(VIEWS,view))showView(view||'explorer');
}
/** Names the chosen language in the address, so that a reload and a copied link keep it. */
function nameLanguage(){
 const url=new URL(location.href);
 url.searchParams.set('lang',translator.language);
 history.replaceState(null,'',url);
}
function inspect(input){apply(input);openView('explorer');$('target').focus();}

const badge=(kind,text)=>element('span',{class:'badge '+kind},text);

function decision(result,input){
 const state=result.allowed?'allow':'block';
 return [
  element('div',{class:'decision-main'},
   element('span',{class:'decision-symbol '+state,'aria-hidden':'true'},result.allowed?'✓':'×'),
   element('div',{},
    element('p',{class:'status-caption'},(result.allowed?'ALLOW':'BLOCK')+' · '+(input.bound?'BOUND ENDPOINT':'PUBLIC CLIENT')),
    element('h3',{id:'decision-title'},result.title))),
  element('p',{class:'decision-detail'},result.detail),
 ];
}
function addressRow(address){
 const range=address.classification;
 return element('div',{class:'address-row'},
  element('div',{class:'address-top'},
   element('code',{},address.ip,element('span',{class:'address-family'},'IPv'+address.family)),
   badge(address.allowed?'allow':'block',address.allowed?'✓ Pass':'× Block')),
  element('p',{class:'classification-label'},range.label),
  element('p',{class:'range-label'},element('span',{class:'mono'},range.cidr),' · '+range.source),
  range.mapped&&element('p',{class:'mapped-note'},'IPv4-mapped IPv6 → ',element('code',{},range.embedded)),
  element('p',{class:'address-reason'},address.reason));
}
function traceItem(step){
 return element('li',{class:'trace-item'},
  element('span',{class:'trace-icon '+step.status,'aria-hidden':'true'},step.status==='pass'?'✓':'×'),
  element('div',{},element('p',{class:'trace-title'},step.label),element('p',{class:'trace-detail'},step.detail)));
}
function renderDecision(input){
 const result=current;
 $('decision-summary').replaceChildren(...decision(result,input));
 $('decision-meta').replaceChildren(...[['Rule',result.code],['Origin',result.target?.origin||'—'],['Method',input.method]]
  .flatMap(([term,value])=>[element('dt',{},term),element('dd',{},value)]));
 $('candidate-count').textContent=result.addresses.length?`${result.addresses.length} candidate${result.addresses.length===1?'':'s'}`:'';
 $('address-results').replaceChildren(...result.addresses.length?result.addresses.map(addressRow):[
  element('p',{class:'address-empty'},'No address evaluated. Resolve the target, configuration or DNS issue shown above.')]);
 $('trace').replaceChildren(...result.trace.map(traceItem));
}
function update(){
 const input=read();
 current=evaluate(input);
 $('endpoint-fields').hidden=!input.bound;
 $('client-help').textContent=input.bound?'Simulates a trusted client bound to this endpoint. The grant never applies to other clients.':'Public unicast only. Configuring an endpoint does not grant access to ordinary URL importers.';
 let literal=false;
 try{
  const target=normalize(input.target);
  literal=!!target.ip;
  $('input-kind').textContent=literal?`IPv${target.ip.family} literal · DNS not needed`:'Hostname · simulated DNS required';
 }catch{$('input-kind').textContent='Target needs attention';}
 $('addresses').disabled=literal;
 $('dns-block').hidden=literal;
 document.querySelectorAll('[data-preset]').forEach(b=>{
  const expected=scenario(PRESETS[+b.dataset.preset].input);
  const active=keys.every(k=>input[k]===expected[k])&&input.bound===expected.bound&&input.allowLoopback===expected.allowLoopback;
  b.classList.toggle('active',active);
  b.setAttribute('aria-pressed',String(active));
 });
 // The decision is a live region: it changes only with the result, not with every key press.
 const signature=JSON.stringify([current,input.bound,input.method]);
 if(signature!==rendered){rendered=signature;renderDecision(input);}
 render();
}
function toast(message){
 clearTimeout(toastTimer);
 $('toast').textContent=message;
 $('toast').hidden=false;
 render();
 toastTimer=setTimeout(()=>$('toast').hidden=true,3200);
}

function atlasRow(range){
 const mapped=range.type==='mapped';
 const exception={private:'Scoped grant only',loopback:'Exact IP + explicit opt-in',mapped:'Normalize embedded IPv4'}[range.type]||'No override';
 return element('tr',{},
  element('td',{class:'range-cell'},element('button',{class:'range-example','data-range':range.cidr.split('/')[0],'aria-label':'Inspect '+range.cidr},range.cidr+' →')),
  element('td',{},range.label,element('small',{},range.source)),
  element('td',{},badge(mapped?'info':'block',mapped?'Classify IPv4':'× Blocked')),
  element('td',{},exception));
}
function renderAtlas(){
 const search=$('range-search').value.toLowerCase(),family=$('family-filter').value;
 const german=document.documentElement.lang==='de';
 const text=range=>[range.cidr,range.label,range.source,german?translate(range.label,'de'):''].join(' ').toLowerCase();
 const filtered=RANGES.filter(r=>(family==='all'||r.net.family===+family)&&text(r).includes(search));
 $('atlas-body').replaceChildren(...filtered.map(atlasRow));
 $('atlas-empty').hidden=!!filtered.length;
 render();
}

const stat=(value,label,kind='')=>element('div',{class:'stat'+kind},element('strong',{},String(value)),element('span',{},label));
function validationRow(result){
 return element('tr',{},
  element('td',{},result.name,element('small',{},result.group)),
  element('td',{},badge(result.allowed?'allow':'block',result.allowed?'Allow':'Block')),
  element('td',{},element('code',{},result.actual.code)),
  element('td',{},badge(result.passed?'allow':'block',result.passed?'✓ Passed':'× Fail')),
  element('td',{},element('button',{class:'text-button','data-case':result.index},'Inspect →')));
}
function runValidation(){
 validation=validateCases(evaluate);
 const passed=validation.filter(v=>v.passed).length;
 $('validation-stats').replaceChildren(
  stat(validation.length,'Representative cases'),
  stat(passed,'Passed expected checks',' success'),
  stat(validation.length-passed,'Failed checks'));
 renderValidation();
}
function renderValidation(){
 const filter=$('test-filter').value;
 const rows=validation.map((v,index)=>({...v,index})).filter(v=>filter==='all'||(filter==='failed'?!v.passed:v.group===filter));
 $('validation-body').replaceChildren(...rows.map(validationRow));
 $('tests-empty').hidden=!!rows.length;
 render();
}

document.querySelectorAll('[data-language]').forEach(b=>b.addEventListener('click',()=>{
 translator.setLanguage(b.dataset.language);
 languageChosen=true;
 nameLanguage();
 renderAtlas();
}));
$('theme').addEventListener('click',()=>{
 const root=document.documentElement;
 const dark=root.dataset.theme==='dark'||(!root.dataset.theme&&matchMedia('(prefers-color-scheme: dark)').matches);
 root.dataset.theme=dark?'light':'dark';
 $('theme').setAttribute('aria-label',dark?'Switch to dark theme':'Switch to light theme');
 render();
});

$('presets').append(...PRESETS.map((preset,index)=>element('button',{class:'preset','data-preset':index,'aria-pressed':'false'},element('strong',{},preset.name),element('span',{},preset.hint))));
$('presets').addEventListener('click',e=>{
 const button=e.target.closest('[data-preset]');
 if(button)apply(scenario(PRESETS[+button.dataset.preset].input));
});
keys.forEach(k=>$(k).addEventListener('input',update));
document.querySelectorAll('[name=client],#allowLoopback').forEach(el=>el.addEventListener('change',update));
$('request-form').addEventListener('submit',e=>{e.preventDefault();update();toast('Policy evaluated · '+current.code);});
$('reset').addEventListener('click',()=>{
 const old=read();
 apply({...DEFAULTS,target:old.target,method:old.method,addresses:old.addresses});
 toast('Policy reset to the public profile');
});

$('copy').addEventListener('click',async()=>{
 try{
  await navigator.clipboard.writeText(JSON.stringify(current,null,2));
  toast('Decision JSON copied');
 }catch{toast('Clipboard unavailable. Use Export scenario to save the inputs.');}
});
$('export').addEventListener('click',()=>{
 const payload={kind:'nr-http-guard-scenario',version:1,model:REVISION,input:read()};
 const url=URL.createObjectURL(new Blob([JSON.stringify(payload,null,2)],{type:'application/json'}));
 element('a',{href:url,download:'nr-http-guard-scenario.json'}).click();
 setTimeout(()=>URL.revokeObjectURL(url),500);
 toast('Scenario exported');
});
$('import-button').addEventListener('click',()=>$('import-file').click());
$('import-file').addEventListener('change',async e=>{
 const file=e.target.files[0];
 if(!file)return;
 let message='Scenario imported';
 try{
  if(file.size>100000)throw new Error('Scenario file exceeds 100 KB.');
  apply({...DEFAULTS,...parseScenario(await file.text())});
 }catch(error){message=error.message;}
 $('action-status').textContent=message;
 toast(message);
 e.target.value='';
});

$('range-search').addEventListener('input',renderAtlas);
$('family-filter').addEventListener('change',renderAtlas);
$('atlas-body').addEventListener('click',e=>{
 const button=e.target.closest('[data-range]');
 if(button)inspect(scenario({target:button.dataset.range}));
});
$('run-tests').addEventListener('click',()=>{
 runValidation();
 toast('Validation complete: '+validation.filter(v=>v.passed).length+' / '+validation.length+' passed');
});
$('test-filter').addEventListener('change',renderValidation);
$('validation-body').addEventListener('click',e=>{
 const button=e.target.closest('[data-case]');
 if(button)inspect(CASES[+button.dataset.case].input);
});

$('range-count').textContent=RANGES.length;
$('test-count').textContent=CASES.length;
$('corpus-revision').textContent='Corpus revision: '+CORPUS.revision;
apply(DEFAULTS);
renderAtlas();
followAddress();
// "hashchange" does not report a step back or forward between two addresses with different languages.
addEventListener('popstate',()=>{
 followAddress();
 if(languageChosen)nameLanguage();
});

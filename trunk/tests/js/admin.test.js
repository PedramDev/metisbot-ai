'use strict';
const fs = require('fs');
const vm = require('vm');
const path = require('path');
const source = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'admin.js'), 'utf8');
let tests = 0, passed = 0, failed = 0, assertions = 0;
function assert(cond, msg) { assertions++; if (!cond) throw new Error(msg || 'assertion failed'); }
function same(a,b,msg){assert(a===b,(msg?msg+' | ':'')+`expected=${JSON.stringify(a)} actual=${JSON.stringify(b)}`);}
async function test(name, fn){tests++;try{await fn();passed++;console.log('PASS | '+name);}catch(e){failed++;console.log('FAIL | '+name+' | '+e.message);}}
function harness(opts={}){
  const listeners={}; const timeouts=[]; let execCalls=0, confirmCalls=0; const query={};
  const document={
    addEventListener(type,fn){listeners[type]=fn;},
    querySelector(sel){return query[sel] || null;},
    execCommand(cmd){execCalls++;return opts.execResult !== false && cmd==='copy';}
  };
  const window={isSecureContext:opts.secure!==false,setTimeout(fn,ms){timeouts.push({fn,ms});return timeouts.length;},confirm(msg){confirmCalls++;return opts.confirmResult!==false;}};
  const navigator={clipboard:opts.clipboard===false?null:{writeText(value){ if(opts.clipboardReject)return Promise.reject(new Error('denied')); return Promise.resolve(value); }}};
  vm.runInNewContext(source,{document,window,navigator,console});
  return {listeners,timeouts,document,window,navigator,query,get execCalls(){return execCalls;},get confirmCalls(){return confirmCalls;}};
}
function button(selector='#target'){
  return {textContent:'Copy',attrs:{'data-metisbot-copy':selector,'data-copied-label':'کپی شد'},getAttribute(k){return this.attrs[k]||null;},closest(sel){return sel==='[data-metisbot-copy]'?this:null;}};
}
function target(value='abc'){
  return {value,textContent:'',selected:false,focused:false,range:null,focus(){this.focused=true;},select(){this.selected=true;},setSelectionRange(a,b){this.range=[a,b];}};
}
function changeInput(checked=true,msg='مطمئن هستید؟'){return {checked,attrs:{'data-metisbot-confirm':msg},getAttribute(k){return this.attrs[k]||null;},closest(sel){return sel==='[data-metisbot-confirm]'?this:null;}};}

(async()=>{
 await test('admin script registers click and change handlers',async()=>{const h=harness();assert(typeof h.listeners.click==='function');assert(typeof h.listeners.change==='function');});
 await test('secure clipboard copies target value and restores label',async()=>{const h=harness();const b=button(),t=target('secret-free');h.query['#target']=t;h.listeners.click({target:b});await Promise.resolve();await Promise.resolve();same('کپی شد',b.textContent);same(1,h.timeouts.length);same(1500,h.timeouts[0].ms);h.timeouts[0].fn();same('Copy',b.textContent);same(0,h.execCalls);});
 await test('clipboard rejection falls back to selection and execCommand',async()=>{const h=harness({clipboardReject:true});const b=button(),t=target('fallback');h.query['#target']=t;h.listeners.click({target:b});await Promise.resolve();await new Promise(r=>setImmediate(r));assert(t.focused);assert(t.selected);same(1,h.execCalls);same('کپی شد',b.textContent);});
 await test('insecure context uses fallback copy directly',async()=>{const h=harness({secure:false});const b=button(),t=target('x');h.query['#target']=t;h.listeners.click({target:b});same(1,h.execCalls);assert(t.selected);});
 await test('missing copy target is a no-op',async()=>{const h=harness();const b=button('#missing');h.listeners.click({target:b});await Promise.resolve();same('Copy',b.textContent);same(0,h.execCalls);same(0,h.timeouts.length);});
 await test('non copy click is ignored',async()=>{const h=harness();h.listeners.click({target:{closest(){return null;}}});same(0,h.execCalls);});
 await test('rejected confirmation unchecks control',async()=>{const h=harness({confirmResult:false});const i=changeInput(true);h.listeners.change({target:i});same(false,i.checked);same(1,h.confirmCalls);});
 await test('accepted confirmation keeps control checked',async()=>{const h=harness({confirmResult:true});const i=changeInput(true);h.listeners.change({target:i});same(true,i.checked);same(1,h.confirmCalls);});
 await test('unchecked confirmation control does not prompt',async()=>{const h=harness({confirmResult:false});const i=changeInput(false);h.listeners.change({target:i});same(false,i.checked);same(0,h.confirmCalls);});
 await test('copy reads textContent when value is empty',async()=>{const h=harness();const b=button(),t=target('');t.textContent='from-text';h.query['#target']=t;h.listeners.click({target:b});await Promise.resolve();await Promise.resolve();same('کپی شد',b.textContent);});
 await test('clipboard API absent uses fallback copy',async()=>{const h=harness({clipboard:false});const b=button(),t=target('legacy');h.query['#target']=t;h.listeners.click({target:b});same(1,h.execCalls);assert(t.focused);assert(t.selected);same(0,t.range[0]);same(6,t.range[1]);});
 await test('fallback without selectable target stays silent',async()=>{const h=harness({clipboard:false});const b=button();h.query['#target']={value:'x'};h.listeners.click({target:b});same(0,h.execCalls);same('Copy',b.textContent);});
 await test('execCommand false does not show copied state',async()=>{const h=harness({clipboard:false,execResult:false});const b=button(),t=target('x');h.query['#target']=t;h.listeners.click({target:b});same(1,h.execCalls);same('Copy',b.textContent);same(0,h.timeouts.length);});
 await test('execCommand exception is contained',async()=>{const h=harness({clipboard:false});h.document.execCommand=()=>{throw new Error('blocked');};const b=button(),t=target('x');h.query['#target']=t;h.listeners.click({target:b});same('Copy',b.textContent);same(0,h.timeouts.length);});
 await test('missing copied label falls back to English Copied',async()=>{const h=harness();const b=button(),t=target('x');delete b.attrs['data-copied-label'];h.query['#target']=t;h.listeners.click({target:b});await Promise.resolve();await Promise.resolve();same('Copied',b.textContent);});
 await test('empty copy selector is a no-op',async()=>{const h=harness();const b=button();b.attrs['data-metisbot-copy']='';h.listeners.click({target:b});await Promise.resolve();same(0,h.execCalls);same('Copy',b.textContent);});
 await test('change event without confirmation target is ignored',async()=>{const h=harness();h.listeners.change({target:{closest(){return null;}}});same(0,h.confirmCalls);});
 await test('confirmation control with empty message does not prompt',async()=>{const h=harness({confirmResult:false});const i=changeInput(true,'');h.listeners.change({target:i});same(true,i.checked);same(0,h.confirmCalls);});
 console.log('=== SUMMARY ===');console.log(`tests=${tests} pass=${passed} fail=${failed} assertions=${assertions}`);console.log(failed?'RESULT=FAIL':'RESULT=PASS');process.exit(failed?1:0);
})();

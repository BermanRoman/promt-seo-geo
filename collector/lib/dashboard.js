(function(){
var d=JSON.parse(document.getElementById('data').textContent),f=document.getElementById('form'),e=document.getElementById('err'),
btn=f.querySelector('button[type=submit]'),inp=document.getElementById('pass'),eye=document.getElementById('eye'),
mk=document.getElementById('mk'),calm=matchMedia('(prefers-reduced-motion: reduce)').matches,back=0;
var COLORS=['#257de0','#f47230','#00b894','#f2a600','#ee7fac','#008a17'],PERIODS=[7,14,30,90];
var tip=document.getElementById('tip');
var face=function(ch,cls){if(mk.textContent!==ch||cls){mk.textContent=ch;mk.className='';void mk.offsetWidth;mk.className=cls||'swap'}};
var mood=function(){face(!inp.value?'🐵':inp.type==='password'?'🙈':'🐵')};mk.className='idle';
inp.addEventListener('input',mood);
eye.addEventListener('click',function(){var show=inp.type==='password';inp.type=show?'text':'password';eye.setAttribute('aria-pressed',String(show));eye.setAttribute('aria-label',show?'Скрыть пароль':'Показать пароль');mood();inp.focus()});
var u=function(s){return Uint8Array.from(atob(s),function(c){return c.charCodeAt(0)})};
// нормализация пароля — как в tools/make-dashboard-key.mjs: регистр, «ё/е», пробелы и знаки препинания не важны
var norm=function(s){return s.normalize('NFC').toLowerCase().replace(/ё/g,'е').replace(/[^\p{L}\p{N}]+/gu,'')};
var plain=function(k){return crypto.subtle.decrypt({name:'AES-GCM',iv:u(d.i)},k,u(d.c)).then(function(b){return new TextDecoder().decode(b)})};
async function key(p){var b=await crypto.subtle.importKey('raw',new TextEncoder().encode(norm(p)),'PBKDF2',false,['deriveKey']);
return crypto.subtle.deriveKey({name:'PBKDF2',salt:u(d.s),iterations:d.n,hash:'SHA-256'},b,{name:'AES-GCM',length:256},true,['decrypt'])}
function open(t){var box=document.getElementById('lock');box.insertAdjacentHTML('afterend',t);box.remove();document.getElementById('root').classList.add('open');var a=document.getElementById('asof'),at=a&&+a.getAttribute('data-at');if(at&&Date.now()/1000-at>36*3600){a.className='att high';a.textContent=a.textContent.replace(/\.$/,'')+' — сбор не обновлялся больше суток.'}charts()}
if(!(window.crypto&&crypto.subtle)){e.textContent='Откройте страницу по защищённой ссылке https://';btn.disabled=true;return}
try{var saved=sessionStorage.getItem('dash-key');if(saved){crypto.subtle.importKey('raw',u(saved),'AES-GCM',true,['decrypt']).then(plain).then(open).catch(function(){sessionStorage.removeItem('dash-key')})}}catch(x){}
f.addEventListener('submit',async function(ev){ev.preventDefault();clearTimeout(back);e.textContent='';btn.disabled=true;inp.disabled=true;eye.disabled=true;var k,t;
try{k=await key(inp.value);t=await plain(k)}catch(x){btn.disabled=false;inp.disabled=false;eye.disabled=false;inp.focus();
if(x&&x.name==='OperationError'){e.textContent='Пароль не подошёл';face('🙊','no');back=setTimeout(mood,900)}else{e.textContent='Не удалось открыть страницу в этом браузере'}return}
face('🍌','yes');var an=mk.getAnimations?mk.getAnimations()[0]:null;if(an&&!calm){try{await an.finished}catch(x){}}
open(t);try{var raw=new Uint8Array(await crypto.subtle.exportKey('raw',k));sessionStorage.setItem('dash-key',btoa(String.fromCharCode.apply(null,raw)))}catch(x){}});
// ── Графики: линии по дням, выбор вида (Посещения / Индексация), срока и рядов. Данные лежат в зашифрованном содержимом.
function el(n,a,t){var e=document.createElementNS('http://www.w3.org/2000/svg',n);for(var k in a)e.setAttribute(k,a[k]);if(t!=null)e.textContent=t;return e}
function nice(v){if(v<=4)return 4;var p=Math.pow(10,Math.floor(Math.log10(v))),m=[1,2,4,5,10];for(var i=0;i<m.length;i++)if(v<=m[i]*p)return m[i]*p;return 10*p}
function fmt(d){return d.slice(8,10)+'.'+d.slice(5,7)}
function charts(){[].forEach.call(document.querySelectorAll('.chart'),function(box){
  var views=JSON.parse(box.getAttribute('data-chart')),st={view:0,period:14,off:{}};
  var bar=document.createElement('div');bar.className='cbar';var leg=document.createElement('div');leg.className='cleg';var plot=document.createElement('div');plot.className='cplot';
  box.appendChild(bar);box.appendChild(plot);box.appendChild(leg);
  function btn(text,on,fn,label){var b=document.createElement('button');b.type='button';b.textContent=text;b.setAttribute('aria-pressed',String(on));if(label)b.setAttribute('aria-label',label);b.addEventListener('click',fn);return b}
  function controls(){bar.textContent='';
    if(views.length>1){var g=document.createElement('span');g.className='cgrp';views.forEach(function(v,i){g.appendChild(btn(v.name,st.view===i,function(){st.view=i;st.off={};draw()}))});bar.appendChild(g)}
    var g2=document.createElement('span');g2.className='cgrp';PERIODS.forEach(function(p){g2.appendChild(btn(p+' дн.',st.period===p,function(){st.period=p;draw()},p+' дней'))});bar.appendChild(g2)}
  function draw(){controls();var v=views[st.view],days=Object.keys(v.data).sort(),last=days[days.length-1];
    plot.textContent='';leg.textContent='';
    if(!days.length){plot.textContent='Данных пока нет.';return}
    // срок: последние N дней до последнего дня с данными, дни без данных остаются пустыми
    var end=new Date(last+'T00:00:00Z'),xs=[];for(var i=st.period-1;i>=0;i--){xs.push(new Date(end-i*864e5).toISOString().slice(0,10))}
    var W=Math.max(280,plot.clientWidth),H=220,L=40,R=10,T=10,B=26,pw=W-L-R,ph=H-T-B,max=0;
    v.series.forEach(function(n,si){if(st.off[si])return;xs.forEach(function(d){var r=v.data[d];if(r&&r[si]!=null&&r[si]>max)max=r[si]})});
    max=nice(max);var svg=el('svg',{width:W,height:H,viewBox:'0 0 '+W+' '+H,role:'img','aria-label':v.name+' по дням'});
    for(var g=0;g<=4;g++){var y=T+ph-ph*g/4;svg.appendChild(el('line',{x1:L,x2:W-R,y1:y,y2:y,'class':g?'gl':'ax'}));svg.appendChild(el('text',{x:L-6,y:y+4,'text-anchor':'end'},String(Math.round(max*g/4))))}
    var X=function(i){return xs.length>1?L+pw*i/(xs.length-1):L+pw/2},Y=function(val){return T+ph-ph*val/max};
    var step=Math.ceil(xs.length/(W<420?4:7));xs.forEach(function(d,i){if((xs.length-1-i)%step===0)svg.appendChild(el('text',{x:X(i),y:H-6,'text-anchor':i===xs.length-1?'end':'middle'},fmt(d)))});
    v.series.forEach(function(n,si){if(st.off[si])return;var path='',pen=false,lastPt=null,single=[];
      xs.forEach(function(d,i){var r=v.data[d],val=r?r[si]:null;if(val==null){pen=false;return}
        var prev=i>0&&v.data[xs[i-1]]&&v.data[xs[i-1]][si]!=null,next=i<xs.length-1&&v.data[xs[i+1]]&&v.data[xs[i+1]][si]!=null;
        path+=(pen?'L':'M')+X(i).toFixed(1)+','+Y(val).toFixed(1);pen=true;lastPt=[X(i),Y(val)];if(!prev&&!next)single.push([X(i),Y(val)])});
      if(path)svg.appendChild(el('path',{d:path,fill:'none',stroke:COLORS[si],'stroke-width':2,'stroke-linejoin':'round','stroke-linecap':'round'}));
      single.concat(lastPt?[lastPt]:[]).forEach(function(p){svg.appendChild(el('circle',{cx:p[0],cy:p[1],r:4,fill:COLORS[si],stroke:'#fff','stroke-width':2}))})});
    var cross=el('line',{y1:T,y2:T+ph,'class':'cross',visibility:'hidden'});svg.appendChild(cross);
    var hit=el('rect',{x:L,y:T,width:pw,height:ph,fill:'transparent'});svg.appendChild(hit);
    var move=function(ev){var r=svg.getBoundingClientRect(),i=Math.round((ev.clientX-r.left-L)/pw*(xs.length-1));i=Math.max(0,Math.min(xs.length-1,i));
      var d=xs[i],row=v.data[d],t=fmt(d)+'.'+d.slice(0,4);v.series.forEach(function(n,si){if(!st.off[si])t+='\n'+n+': '+(row&&row[si]!=null?row[si]:'нет данных')});
      cross.setAttribute('x1',X(i));cross.setAttribute('x2',X(i));cross.setAttribute('visibility','visible');
      tip.textContent=t;tip.hidden=false;var w=tip.offsetWidth,h=tip.offsetHeight;tip.style.left=Math.max(8,Math.min(ev.clientX+14,innerWidth-w-8))+'px';tip.style.top=Math.max(8,ev.clientY-h-12)+'px'};
    hit.addEventListener('pointermove',move);hit.addEventListener('pointerdown',move);hit.addEventListener('pointerleave',function(){cross.setAttribute('visibility','hidden');tip.hidden=true});
    plot.appendChild(svg);
    v.series.forEach(function(n,si){var b=btn(n,!st.off[si],function(){st.off[si]=!st.off[si];draw()});var i=document.createElement('i');i.style.background=COLORS[si];b.insertBefore(i,b.firstChild);leg.appendChild(b)})}
  draw();var t;addEventListener('resize',function(){clearTimeout(t);t=setTimeout(draw,150)});
})}
// подсказка при наведении: расшифрованное содержимое вставляется без своих скриптов, поэтому обработчик живёт здесь
var show=function(t,x,y){tip.textContent=t.getAttribute('data-tip');tip.hidden=false;var w=tip.offsetWidth,h=tip.offsetHeight;
tip.style.left=Math.max(8,Math.min(x+14,innerWidth-w-8))+'px';tip.style.top=(y-h-12<8?y+18:y-h-12)+'px'};
document.addEventListener('pointermove',function(ev){var t=ev.target.closest&&ev.target.closest('[data-tip]');if(t)show(t,ev.clientX,ev.clientY);else if(!(ev.target.closest&&ev.target.closest('.cplot')))tip.hidden=true});
document.addEventListener('focusin',function(ev){var t=ev.target.closest&&ev.target.closest('[data-tip]');if(t){var r=t.getBoundingClientRect();show(t,r.left+r.width/2,r.top)}});
document.addEventListener('focusout',function(){tip.hidden=true});
})();

// Встроенные скрипты движка. Проверка готового HTML (scripts/lib/markup.mjs) пропускает только эти тексты дословно.
import { scriptJson } from './text.mjs';

export const PRINT_SCRIPT = String.raw`addEventListener('beforeprint',function(){document.querySelectorAll('.faq details').forEach(function(d){d.open=true;});});`;

// Яндекс Метрика: считает только на настоящем домене — локальный просмотр и превью в статистику не попадают
export const metrikaScript = (id, host) => `(function(){const id = ${scriptJson(id)};const hostRe = ${scriptJson(`(^|\\.)${host.replace(/\./g, '\\.')}$`)};
` + String.raw`(function(m,e,t,r,i,k,a){m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};
m[i].l=1*new Date();if(!new RegExp(hostRe).test(location.hostname))return;
for(var j=0;j<document.scripts.length;j++){if(document.scripts[j].src===r){return;}}
k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a)})
(window,document,'script','https://mc.yandex.ru/metrika/tag.js','ym');
ym(id,'init',{webvisor:true,clickmap:true,accurateTrackBounce:true,trackLinks:true});
document.addEventListener('click',function(e){var a=e.target.closest&&e.target.closest('a[href]');if(a&&a.dataset.goal)ym(id,'reachGoal',a.dataset.goal);});
// read_to_end — долистал до конца материала; read — дошёл до конца не раньше чем через 3 минуты (прочитал, а не пролистал)
var end=document.querySelector('[data-read-end]'),t0=Date.now(),seen=false,read=false;
if(end&&'IntersectionObserver' in window){var io=new IntersectionObserver(function(es){if(!es[0].isIntersecting)return;
  if(!seen){seen=true;ym(id,'reachGoal','read_to_end');}
  if(!read&&Date.now()-t0>=180000){read=true;ym(id,'reachGoal','read');io.disconnect();}});io.observe(end);}
})();`;

(()=>{'use strict';
const nav=document.getElementById('navigation');
const toggle=document.querySelector('.menu-btn');
const dialog=document.getElementById('briefDialog');
const status=document.getElementById('briefStatus');
const form=document.getElementById('briefForm');
const year=document.getElementById('year');
const filterButtons=Array.from(document.querySelectorAll('[data-filter]'));
const portfolioCards=Array.from(document.querySelectorAll('.portfolio-card[data-category]'));
const portfolioCount=document.getElementById('portfolio-count');
filterButtons.forEach(button=>button.addEventListener('click',()=>{
 const category=button.dataset.filter;
 let count=0;
 filterButtons.forEach(item=>{const selected=item===button;item.classList.toggle('active',selected);item.setAttribute('aria-pressed',String(selected));});
 portfolioCards.forEach(card=>{const show=category==='all'||card.dataset.category===category;card.hidden=!show;if(show)count++;});
 if(portfolioCount)portfolioCount.textContent='Показано '+count+' '+(count===1?'проект':count>=2&&count<=4?'проекта':'проектов');
}));
if(year)year.textContent=new Date().getFullYear();
const scrim=document.querySelector('.menu-scrim');
const closeMenu=({restoreFocus=false}={})=>{
  const wasOpen=nav?.classList.contains('open');
  nav?.classList.remove('open');
  document.body.classList.remove('menu-open');
  toggle?.setAttribute('aria-expanded','false');
  toggle?.setAttribute('aria-label','Открыть меню');
  if(restoreFocus&&wasOpen)toggle?.focus();
};
toggle?.addEventListener('click',()=>{
  const opening=!nav?.classList.contains('open');
  nav?.classList.toggle('open',opening);
  document.body.classList.toggle('menu-open',opening&&window.innerWidth<=1060);
  toggle.setAttribute('aria-expanded',String(opening));
  toggle.setAttribute('aria-label',opening?'Закрыть меню':'Открыть меню');
  if(opening)nav?.querySelector('a')?.focus({preventScroll:true});
});
scrim?.addEventListener('click',()=>closeMenu());
nav?.querySelectorAll('a').forEach(a=>a.addEventListener('click',()=>closeMenu()));
document.addEventListener('keydown',e=>{
  if(e.key==='Escape')closeMenu({restoreFocus:true});
});
document.addEventListener('click',e=>{
  if(!nav?.contains(e.target)&&!toggle?.contains(e.target)&&!scrim?.contains(e.target))closeMenu();
});
window.addEventListener('resize',()=>{if(window.innerWidth>1060)closeMenu()});
document.querySelectorAll('[data-brief]').forEach(b=>b.addEventListener('click',()=>{closeMenu();status.textContent='';if(dialog?.showModal)dialog.showModal();else dialog?.setAttribute('open','')}));
document.querySelector('.close-dialog')?.addEventListener('click',()=>dialog?.close());
dialog?.addEventListener('click',e=>{if(e.target===dialog)dialog.close()});
form?.addEventListener('submit',async e=>{e.preventDefault();if(!form.reportValidity())return;const data=new FormData(form);
const request=['Заявка с сайта KHAIBULAEV WEB STUDIO','Имя: '+String(data.get('name')||'').trim(),'Контакт: '+String(data.get('contact')||'').trim(),'Услуга: '+String(data.get('service')||'').trim(),'Описание: '+String(data.get('message')||'').trim()].join('\n');
try{await navigator.clipboard.writeText(request);status.textContent='Текст заявки скопирован. Отправка на сервер пока не подключена.'}catch{status.textContent='Копирование недоступно в этом браузере. Выделите текст заявки ниже и скопируйте вручную.';let area=document.getElementById('copyFallback');if(!area){area=document.createElement('textarea');area.id='copyFallback';area.setAttribute('aria-label','Текст заявки для копирования');area.rows=6;area.style.width='100%';status.after(area)}area.value=request;area.focus();area.select()}
});
})();
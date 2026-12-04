(()=>{'use strict';
const nav=document.getElementById('navigation');
const toggle=document.querySelector('.menu-btn');
const dialog=document.getElementById('briefDialog');
const status=document.getElementById('briefStatus');
const form=document.getElementById('briefForm');
const year=document.getElementById('year');
const filterButtons=Array.from(document.querySelectorAll('[data-filter]'));
const getPortfolioCards=()=>Array.from(document.querySelectorAll('.portfolio-card[data-category]'));
const portfolioCount=document.getElementById('portfolio-count');
filterButtons.forEach(button=>button.addEventListener('click',()=>{
 const category=button.dataset.filter;
 let count=0;
 filterButtons.forEach(item=>{const selected=item===button;item.classList.toggle('active',selected);item.setAttribute('aria-pressed',String(selected));});
 getPortfolioCards().forEach(card=>{const show=category==='all'||card.dataset.category===category;card.hidden=!show;if(show)count++;});
 if(portfolioCount)portfolioCount.textContent='Показано '+count+' '+(count===1?'проект':count>=2&&count<=4?'проекта':'проектов');
}));

const projectNode=(tag,cls,txt)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(txt!==undefined)n.textContent=txt;return n;};
const projectLink=(p,cls)=>{const n=projectNode('a',cls);n.href=p.url;n.target='_blank';n.rel='noopener noreferrer';return n;};
const projectImage=p=>{const n=projectNode('img');n.src='/assets/'+p.image;n.alt=p.name;n.loading='lazy';return n;};
(async()=>{
 try{
  const res=await fetch('/admin/projects.php',{cache:'no-store',credentials:'omit'});
  if(!res.ok)return;
  const data=await res.json(); if(!Array.isArray(data.projects))return;
  const categories={education:'ОБРАЗОВАНИЕ',cms:'CMS',games:'ИНТЕРАКТИВ',apps:'ВЕБ-ПРИЛОЖЕНИЯ'};
  const allowed=['project1.webp','project2.webp','project3.webp','project4.webp','project-cms-dagstudio.svg','project-islam-quiz.svg','kh-only.webp'];
  const rows=data.projects.filter(p=>p&&['name','subtitle','description','url','image','category'].every(k=>typeof p[k]==='string')&&/^https?:\/\//i.test(p.url)&&allowed.includes(p.image)&&Object.hasOwn(categories,p.category));
  if(rows.length!==data.projects.length)return;
  const showcase=document.querySelector('.projects-showcase'),grid=document.getElementById('portfolio-grid');
  if(!showcase||!grid)return;
  const a=document.createDocumentFragment(),b=document.createDocumentFragment();
  rows.forEach((p,i)=>{
   const no=String(i+1).padStart(2,'0');
   const item=projectLink(p,'project-item');item.append(projectImage(p),projectNode('strong','',p.name),projectNode('span','',p.subtitle));a.append(item);
   const card=projectNode('article','portfolio-card');card.dataset.category=p.category;card.dataset.index=no;
   const pic=projectLink(p,'portfolio-image');pic.dataset.index=no;pic.setAttribute('aria-label','Открыть '+p.name);pic.append(projectImage(p));
   const content=projectNode('div','portfolio-content'),link=projectLink(p,'portfolio-link');link.append(document.createTextNode('Перейти к проекту '),projectNode('span','','↗'));
   content.append(projectNode('span','portfolio-kind',no+' / '+categories[p.category]),projectNode('h3','',p.name),projectNode('p','',p.description),link);card.append(pic,content);b.append(card);
  });
  if(!rows.length){a.append(projectNode('p','','Проекты пока не опубликованы.'));b.append(projectNode('p','','Проекты пока не опубликованы.'));}
  showcase.replaceChildren(a);grid.replaceChildren(b);
  const total=document.querySelector('.portfolio-project-total strong');if(total)total.textContent=String(rows.length).padStart(2,'0');
  const toolbar=document.querySelector('.portfolio-toolbar-label');if(toolbar)toolbar.textContent='ИЗБРАННЫЕ РАБОТЫ / '+(rows.length?'01—'+String(rows.length).padStart(2,'0'):'00');
  (filterButtons.find(x=>x.classList.contains('active'))||filterButtons[0])?.click();
 }catch{/* static portfolio remains available */}
})();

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
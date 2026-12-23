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
const projectImage=(p,feature)=>{
 const n=projectNode('img');n.src='/assets/'+p.image;n.alt=feature?.alt||p.name;n.loading='lazy';
 if(feature){n.width=800;n.height=480;n.decoding='async';}
 return n;
};
(async()=>{
 try{
  const res=await fetch('/admin/projects.php',{cache:'no-store',credentials:'omit'});
  if(!res.ok)return;
  const data=await res.json(); if(!Array.isArray(data.projects))return;
  const categories={education:'ОБРАЗОВАНИЕ',cms:'CMS',games:'ИНТЕРАКТИВ',apps:'ВЕБ-ПРИЛОЖЕНИЯ'};
  const allowed=['project1.webp','project2.webp','project3.webp','project4.webp','project-cms-dagstudio.svg','project-islam-quiz.svg','project-khaib-football.svg','project-khaib-player.svg','kh-only.webp'];
  const rows=data.projects.filter(p=>p&&['name','subtitle','description','url','image','category'].every(k=>typeof p[k]==='string')&&/^https?:\/\//i.test(p.url)&&allowed.includes(p.image)&&Object.hasOwn(categories,p.category));
  if(rows.length!==data.projects.length)return;
  const showcase=document.querySelector('.projects-showcase'),grid=document.getElementById('portfolio-grid');
  if(!showcase||!grid)return;
  // Use the same artwork, details and calls to action as the static page.
  // Never apply featured copy to a custom project that happens to use its image.
  const features=new Map(Array.from(grid.querySelectorAll('.portfolio-card-feature'),card=>{
   const cover=card.querySelector('.portfolio-image img'),link=card.querySelector('.portfolio-link');
   return [link.href,{image:cover.getAttribute('src').split('/').pop(),category:card.dataset.category,
    alt:cover.alt,kind:card.querySelector('.portfolio-kind').textContent.split(' / ')[1],
    tags:card.querySelector('.project-tags'),cta:link.firstChild.textContent.trim()}];
  }));
  const a=document.createDocumentFragment(),b=document.createDocumentFragment();
  rows.forEach((p,i)=>{
   const no=String(i+1).padStart(2,'0'),candidate=features.get(p.url);
   const feature=candidate&&candidate.image===p.image&&candidate.category===p.category?candidate:null;
   const item=projectLink(p,feature?'project-item project-item-feature':'project-item');
   if(feature)item.setAttribute('aria-label',feature.cta+': '+p.name);
   item.append(projectImage(p,feature),projectNode('strong','',p.name),projectNode('span','',p.subtitle));a.append(item);
   const card=projectNode('article',feature?'portfolio-card portfolio-card-feature':'portfolio-card');card.dataset.category=p.category;card.dataset.index=no;
   const pic=projectLink(p,'portfolio-image');pic.dataset.index=no;pic.setAttribute('aria-label',feature?feature.cta+': '+p.name:'Открыть '+p.name);pic.append(projectImage(p,feature));
   const content=projectNode('div','portfolio-content'),link=projectLink(p,'portfolio-link');link.append(document.createTextNode((feature?.cta||'Перейти к проекту')+' '),projectNode('span','','↗'));
   content.append(projectNode('span','portfolio-kind',no+' / '+(feature?.kind||categories[p.category])),projectNode('h3','',p.name),projectNode('p','',p.description));
   if(feature)content.append(feature.tags.cloneNode(true));
   content.append(link);card.append(pic,content);b.append(card);
  });
  if(!rows.length){a.append(projectNode('p','','Проекты пока не опубликованы.'));b.append(projectNode('p','','Проекты пока не опубликованы.'));}
  showcase.replaceChildren(a);grid.replaceChildren(b);
  const total=document.querySelector('.portfolio-project-total strong');if(total)total.textContent=String(rows.length).padStart(2,'0');
  const toolbar=document.querySelector('.portfolio-toolbar-label');if(toolbar)toolbar.textContent='ИЗБРАННЫЕ РАБОТЫ / '+(rows.length?'01—'+String(rows.length).padStart(2,'0'):'00');
  filterButtons.forEach(button=>{button.hidden=button.dataset.filter!=='all'&&!rows.some(p=>p.category===button.dataset.filter);});
  (filterButtons.find(x=>!x.hidden&&x.classList.contains('active'))||filterButtons[0])?.click();
 }catch{/* static portfolio remains available */}
})();

(async()=>{
 try{
  const res=await fetch('/admin/site-settings.php',{cache:'no-store',credentials:'omit'});
  if(!res.ok)return;
  const data=await res.json();
  if(!data||!data.settings||typeof data.settings!=='object')return;
  const settings=data.settings;
  document.querySelectorAll('[data-site-setting]').forEach(node=>{
   const key=node.dataset.siteSetting;
   if(typeof settings[key]==='string')node.textContent=settings[key];
  });
  if(typeof settings.pageTitle==='string'){
   document.title=settings.pageTitle;
   const socialTitle=document.querySelector('meta[property="og:title"]');
   if(socialTitle)socialTitle.content=settings.pageTitle;
  }
  if(typeof settings.metaDescription==='string'){
   const description=document.querySelector('[data-site-meta="metaDescription"]');
   const socialDescription=document.querySelector('meta[property="og:description"]');
   if(description)description.content=settings.metaDescription;
   if(socialDescription)socialDescription.content=settings.metaDescription;
  }
 }catch{/* page keeps its built-in text if settings are unavailable */}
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
form?.addEventListener('submit',async e=>{
 e.preventDefault();
 if(!form.reportValidity())return;
 const data=new FormData(form);
 const button=form.querySelector('.submit-brief');
 if(button?.disabled)return;
 if(button)button.disabled=true;
 status.textContent='Отправляем обращение…';
 try{
  const res=await fetch('/admin/submit-inquiry.php',{
   method:'POST',
   headers:{'Content-Type':'application/json','Accept':'application/json'},
   credentials:'omit',
   body:JSON.stringify({
    name:String(data.get('name')||'').trim(),
    contact:String(data.get('contact')||'').trim(),
    service:String(data.get('service')||'').trim(),
    message:String(data.get('message')||'').trim(),
    consent:data.get('consent')==='1',
    website:String(data.get('website')||'')
   })
  });
  const result=await res.json().catch(()=>null);
  if(!res.ok||!result?.ok)throw new Error(result?.error||'Не удалось отправить обращение.');
  status.textContent=result.message||'Спасибо! Обращение отправлено.';
  form.reset();
 }catch(error){
  status.textContent=error instanceof Error?error.message:'Не удалось отправить обращение. Попробуйте позже.';
 }finally{
  if(button)button.disabled=false;
 }
});
})();

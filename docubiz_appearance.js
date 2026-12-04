(() => {
  'use strict';
  const key = 'docubiz.appearance.v1.' + document.currentScript.dataset.user;
  const defaults = {theme:'light', density:'default', sidebar:'recent'};
  const choices = {theme:['light','dark','system'],density:['default','compact'],sidebar:['recent','none']};
  const media = matchMedia('(prefers-color-scheme: dark)');
  const root = document.documentElement;
  function read() {
    const result = {...defaults};
    try { const saved = JSON.parse(localStorage.getItem(key) || '{}');
      for (const k of Object.keys(choices)) if (choices[k].includes(saved?.[k])) result[k] = saved[k];
    } catch (_) {}
    return result;
  }
  let prefs = read();
  function apply() {
    root.dataset.dbTheme = prefs.theme === 'system' ? (media.matches ? 'dark' : 'light') : prefs.theme;
    root.dataset.dbDensity = prefs.density;
    root.dataset.dbSidebar = prefs.sidebar;
    document.querySelectorAll('[data-appearance-key]').forEach(el => {
      const active = prefs[el.dataset.appearanceKey] === el.dataset.appearanceValue;
      el.classList.toggle('active',active); el.setAttribute('aria-pressed', String(active));
    });
    const select = document.getElementById('appearanceSidebar');
    if (select) select.value = prefs.sidebar;
  }
  function save(k,v) {
    if (!choices[k]?.includes(v)) return;
    prefs = {...prefs,[k]:v}; apply();
    const status = document.getElementById('appearanceStatus');
    try { localStorage.setItem(key,JSON.stringify(prefs)); if(status) status.textContent='Appearance preference saved.'; }
    catch (_) { if(status) status.textContent='Applied for this page only: browser storage is unavailable.'; }
  }
  apply();
  if (media.addEventListener) media.addEventListener('change',apply); else media.addListener(apply);
  window.addEventListener('storage',e=>{if(e.key===key||e.key===null){prefs=read();apply();}});
  document.addEventListener('DOMContentLoaded',()=>{
    const sidebar=document.querySelector('.sidebar');
    const nav=sidebar?.querySelector('.sidebar-menu');
    const bell=document.querySelector('[data-notification-bell]');
    if(nav && bell){
      const btn=document.createElement('button'); btn.type='button'; btn.className='menu-item db-recent-shortcut'; btn.title='Recent Changes';
      btn.innerHTML='<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l4 2"/></svg><span>Recent Changes</span>';
      btn.addEventListener('click',()=>bell.click()); nav.after(btn);
    }
    document.querySelectorAll('[data-appearance-key]').forEach(el=>el.addEventListener('click',()=>save(el.dataset.appearanceKey,el.dataset.appearanceValue)));
    document.getElementById('appearanceSidebar')?.addEventListener('change',e=>save('sidebar',e.target.value));
    apply();
  });
})();

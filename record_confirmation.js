/* Shared confirmation for persisted record edits and deletions. */
(() => {
  'use strict';
  if (window.DocubizConfirm) return;
  let dialog, pending = null, previous = null;
  function create() {
    const style = document.createElement('style');
    style.textContent = `#docubizRecordConfirm{box-sizing:border-box;width:min(420px,calc(100% - 32px));max-height:calc(100% - 32px);border:0;border-radius:12px;background:#fff;color:#202c3d;padding:24px;font-family:Poppins,sans-serif;font-size:14px;line-height:1.6;box-shadow:0 12px 32px #0003;position:fixed;inset:0;height:fit-content;margin:auto}#docubizRecordConfirm::backdrop{background:rgba(0,0,0,.42)}#docubizRecordConfirm h2{margin:0 0 12px;font:600 21px/1.35 Poppins,sans-serif;color:#202c3d}#docubizRecordConfirm p{margin:0 0 24px;font:inherit;color:inherit}#docubizRecordConfirm .drc-actions{display:flex;justify-content:flex-end;gap:8px;flex-wrap:wrap}#docubizRecordConfirm button{font:inherit;min-height:36px;border:1px solid #ddd;border-radius:8px;padding:7px 16px;background:#fff;color:#122b49;cursor:pointer}#docubizRecordConfirm .drc-yes{background:#122b49;color:#fff;border-color:#122b49}`;
    document.head.append(style);
    dialog = document.createElement('dialog');
    dialog.id = 'docubizRecordConfirm';
    dialog.setAttribute('aria-labelledby','drcTitle');
    dialog.setAttribute('aria-describedby','drcMessage');
    dialog.innerHTML='<h2 id="drcTitle"></h2><p id="drcMessage"></p><div class="drc-actions"><button type="button" class="drc-no">Cancel</button><button type="button" class="drc-yes">Confirm</button></div>';
    document.body.append(dialog);
    const finish = confirmed => {
      const action = pending, focus = previous;
      pending = null; previous = null;
      dialog.close();
      if (focus?.isConnected) focus.focus();
      if (action) action(confirmed);
    };
    dialog.querySelector('.drc-no').onclick = () => finish(false);
    dialog.querySelector('.drc-yes').onclick = () => finish(true);
    dialog.addEventListener('cancel',e=>{e.preventDefault();finish(false);});
    dialog.addEventListener('keydown',e=>{if(e.key==='Escape') e.stopPropagation();});
    dialog.addEventListener('click',e=>{if(e.target===dialog){const r=dialog.getBoundingClientRect();if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)finish(false);}});
  }
  function ask(title,message,label,action,onResult) {
    if (!dialog) create();
    if (dialog.open) { if (onResult) onResult(false); return; }
    previous=document.activeElement;pending=confirmed=>{ if(onResult) onResult(confirmed); if(confirmed && action) action(); };
    dialog.querySelector('h2').textContent=title;
    dialog.querySelector('p').textContent=message;
    dialog.querySelector('.drc-yes').textContent=label;
    try { dialog.showModal(); dialog.querySelector('.drc-no').focus(); } catch (error) { pending=null; previous=null; if(onResult) onResult(false); console.error('Unable to open confirmation',error); }
  }
  function guardForm(form, getPrompt) {
    if(!form || form.dataset.docubizGuard === "1") return;
    let confirmed=false;
    form.addEventListener('submit',e=>{
      if(confirmed || e.defaultPrevented){return;}
      const prompt=getPrompt();if(!prompt)return;
      e.preventDefault();
      const submitter=e.submitter;
      ask(...prompt,()=>{
        if(!form.reportValidity())return;
        confirmed=true;
        try { if(submitter?.form===form)form.requestSubmit(submitter);else form.requestSubmit(); }
        finally {confirmed=false;}
      });
    });
    form.dataset.docubizGuard="1";
  }
  function request(title,message,label='Confirm'){return new Promise(resolve=>ask(title,message,label,null,resolve));}
  window.DocubizConfirm={ask,request,guardForm,isOpen:()=>!!dialog?.open};
})();

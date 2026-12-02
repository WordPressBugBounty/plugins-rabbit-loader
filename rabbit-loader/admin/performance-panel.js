(function(){
  if (!window.RL6Panel || !document.getElementById('rl6-performance-panel')) return;
  let busy=false;
  async function refresh(){
    if (busy || document.hidden) return;
    busy=true;
    try {
      const body=new URLSearchParams({action:'rl6_performance_panel',nonce:RL6Panel.nonce});
      const res=await fetch(RL6Panel.url,{method:'POST',credentials:'same-origin',body});
      const data=await res.json();
      const node=document.getElementById('rl6-performance-panel');
      if(data.success && data.data.html && node && !node.contains(document.activeElement)) node.outerHTML=data.data.html;
    } catch(e) {} finally {busy=false;}
  }
  refresh(); setInterval(refresh,15000);
})();

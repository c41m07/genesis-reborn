const network=document.querySelector('[data-jump-network]');
 const colony=network?.querySelector('#hall-jump-colony');
 if(colony){
   const available=Array.from(network.querySelectorAll('[data-point][data-ready="1"]'),p=>p.dataset.point);
   const render=()=>{const target=colony.selectedOptions[0]?.dataset.name;
     if(!target)return;
     document.querySelector('#jump-connection').textContent=available.length
       ? available.join(', ')+' ↔ '+target+' · Liaison indisponible jusqu’à la mise en service du nouveau point.'
       : target+' · Aucun autre point actif pour établir une liaison.';};
   colony.addEventListener('change',render);
   if(!colony.value&&colony.options.length>1)colony.selectedIndex=1;
   render();
 }

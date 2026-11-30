(function(){
var rel=document.body.getAttribute('data-rel')||'';
var q=document.getElementById('q'),res=document.getElementById('res'),sel=-1,cur=[];
// подсветка текущей страницы и раскрытие своей области в меню
var path=location.pathname.split('/').pop();
document.querySelectorAll('aside a').forEach(function(a){if(a.getAttribute('href').split('/').pop()===path){a.className+=' cur';var d=a.closest('details');if(d)d.open=true;}});
function norm(s){return (s||'').toLowerCase();}
function run(){
  var t=norm(q.value).trim();if(t.length<2){res.style.display='none';return;}
  var words=t.split(/\s+/),out=[];
  (window.DOCINDEX||[]).forEach(function(e){
    var n=norm(e.n),d=norm(e.d),s=0;
    for(var i=0;i<words.length;i++){var w=words[i];
      if(n===w)s+=100;else if(n.indexOf(w)===0||n.indexOf('::'+w)>=0)s+=40;else if(n.indexOf(w)>=0)s+=20;else if(d.indexOf(w)>=0)s+=5;else if(norm(e.a).indexOf(w)>=0)s+=2;else{s=0;break;}}
    if(s>0)out.push([s+(e.t==='class'?3:0),e]);
  });
  out.sort(function(a,b){return b[0]-a[0]});cur=out.slice(0,40);sel=-1;
  res.innerHTML=cur.length?cur.map(function(x,i){var e=x[1];return '<a href="'+rel+e.u+'" data-i="'+i+'"><span class="k">'+(e.t==='class'?'класс':'метод')+'</span>'+e.n.replace(/</g,'&lt;')+(e.d?'<small>'+e.d.replace(/</g,'&lt;')+'</small>':'')+'</a>';}).join(''):'<a>ничего не найдено</a>';
  res.style.display='block';
}
q.addEventListener('input',run);
q.addEventListener('keydown',function(ev){
  var as=res.querySelectorAll('a[data-i]');
  if(ev.key==='ArrowDown'||ev.key==='ArrowUp'){ev.preventDefault();sel=Math.max(0,Math.min(as.length-1,sel+(ev.key==='ArrowDown'?1:-1)));as.forEach(function(a,i){a.className=i===sel?'sel':''});if(as[sel])as[sel].scrollIntoView({block:'nearest'});}
  else if(ev.key==='Enter'&&as[Math.max(sel,0)]){location.href=as[Math.max(sel,0)].href;}
  else if(ev.key==='Escape'){res.style.display='none';q.blur();}
});
document.addEventListener('click',function(e){if(!e.target.closest('.search'))res.style.display='none';});
document.addEventListener('keydown',function(e){if(e.key==='/'&&document.activeElement!==q&&!/input|textarea/i.test(document.activeElement.tagName)){e.preventDefault();q.focus();}});
})();

(function () {
'use strict';
const el=id=>document.getElementById(id);
function svg(tag, attributes = {}) {
    const node = document.createElementNS('http://www.w3.org/2000/svg', tag);
    for (const key of Object.keys(attributes)) node.setAttribute(key, attributes[key]);
    return node;
}
function rect(x,y,color){
    return svg('rect', {x:x*20+0.5, y:y*20+0.5, width:19, height:19, rx:1.5, fill:color});
}
function mark(x,y,s,color='white'){
    const node=svg('text', {x:x*20+10, y:y*20+15, 'text-anchor':'middle', fill:color, 'font-size':14, 'font-weight':'bold'});
    node.textContent=s;
    return node;
}
function draw(id,fragment){
    const grid=el(id);
    grid.textContent='';
    grid.appendChild(fragment);
}
function show(id,ok,text){
    el(id).classList.toggle('bad',!ok);
    el(id).textContent=(ok?'Pose possible. ':'Pose refusée. ')+text;
}
// Les cases de départ se propagent même si le Poste bloque la marche.
function fill(seeds,walls,limit){
    const seen=new Set(seeds.map(String)), queue=seeds.slice();
    for(let i=0;i<queue.length;i++){
        const [x,y]=queue[i];
        for(let dx=-1;dx<=1;dx++)for(let dy=-1;dy<=1;dy++){
            const next=[x+dx,y+dy], key=String(next);
            if(seen.has(key))continue;
            seen.add(key);
            if(seen.size>limit)return seen;
            if(!walls.has(key))queue.push(next);
        }
    }
    return seen;
}
let territory=null,preview=null;
function fort(){
    const walls=new Set(), seeds=[[6,6],[6,7]];
    for(let i=3;i<=9;i++){
        for(const cell of [[3,i],[9,i],[i,3],[i,9]])walls.add(String(cell));
    }
    const gaps={closed:[],door:[6],breach:[6,7],corner:[3],broken:[4,6,8],gone:[]}[el('shape').value];
    for(const x of gaps)walls.delete(x+',3');
    if(el('shape').value==='gone')walls.clear();
    const door=gaps.includes(6)&&el('allow').checked&&[4,5,7,8].every(x=>walls.has(x+',3'));
    if(door)walls.add('6,3');
    const seen=territory || fill(seeds,walls,91);
    preview=seen;
    const valid=seen.size>=49&&seen.size<=91;
    el('place').disabled=!valid;
    el('place').hidden=territory!==null;
    el('destroy').hidden=territory===null;
    el('allow').disabled=territory!==null;
    const drawing=document.createDocumentFragment();
    for(let y=0;y<13;y++)for(let x=0;x<13;x++){
        const key=x+','+y, outside=x<3||x>9||y<3||y>9;
        drawing.append(rect(x,y,walls.has(key)?'#625c52':seen.has(key)?(outside?'#dfa259':'#94cbbb'):'#faf7ef'));
    }
    for(const [x,y] of seeds)drawing.append(rect(x,y,'#17584f'),mark(x,y,'P'));
    if(door)drawing.append(rect(6,3,'#906318'),mark(6,3,'◆'));
    if(el('walker').checked)drawing.append(mark(6,gaps.includes(6)?3:4,'●','#40184d'));
    draw('fort',drawing);
    if(territory){
        el('result').classList.remove('bad');
        el('result').textContent='Poste actif. '+territory.size+' cases contrôlées. La frontière reste fixe.';
        return;
    }
    show('result',valid,seen.size>91?
        'L’influence s’échappe. Arrêt à la 92ᵉ case, dès le dépassement du maximum.':
        '49 cases, dont '+(door?'23 murs et une entrée praticable.':'24 murs.')+' Les deux cases du Poste sont incluses.');
}
function pair(){
    const gap=+el('gap').value, a=+el('a').value,b=+el('b').value, required=Math.max(a,b);
    const ok=gap>=required, y1=1+Math.floor((8-gap)/2), y2=y1+5+gap;
    el('gapText').textContent=gap<0?'mur partagé':gap+' case'+(gap===1?'':'s');
    el('aText').textContent=a;
    el('bText').textContent=b;
    const drawing=document.createDocumentFragment();
    const defs=svg('defs');
    const pattern=svg('pattern',{id:'bands',width:8,height:8,patternUnits:'userSpaceOnUse'});
    pattern.appendChild(svg('path',{d:'M0 8L8 0',stroke:'#ad956e','stroke-width':1}));
    defs.appendChild(pattern);
    drawing.appendChild(defs);
    for(let y=0;y<20;y++)for(let x=0;x<19;x++)drawing.append(rect(x,y,'#faf7ef'));
    for(let x=1;x<=17;x++)for(let y=y1+5;y<y2;y++)drawing.append(rect(x,y,'url(#bands)'));
    for(const [top,side,tone,dark] of [[y1,2,'#94cbbb','#17584f'],[y2,16,'#a8bcd9','#324d76']]){
        for(let x=1;x<=17;x++)for(let dy=0;dy<5;dy++){
            drawing.append(rect(x,top+dy,x===1||x===17||dy===0||dy===4?dark:tone));
        }
        for(const dy of [1,2])drawing.append(rect(side,top+dy,dark),mark(side,top+dy,side===2?'A':'B'));
    }
    if(!ok)for(let x=1;x<=17;x++)drawing.append(rect(x,y1+4,'#b14b32'),rect(x,y2,'#b14b32'));
    draw('pair',drawing);
    show('verdict',ok,'Distance entre Postes de 14 cases. Distance entre territoires de '+(gap+1)+
        '. Il faut au moins '+required+' cases libres.'+(gap<0?' Les enceintes partagent 17 cases.':''));
}
el('place').addEventListener('click',()=>{
    territory=new Set(preview);
    fort();
});
el('destroy').addEventListener('click',()=>{territory=null;fort()});
for(const id of ['shape','allow','walker'])el(id).addEventListener('change',fort);
for(const id of ['gap','a','b']){
    el(id).addEventListener('input',pair);
    el(id).addEventListener('change',pair);
}
fort();
pair();
el('startup').hidden=true;
el('simulator').hidden=false;
})();

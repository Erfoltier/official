const {chromium}=require('playwright');
(async()=>{
 const [,,mode,out]=process.argv;
 const b=await chromium.launch(); const p=await b.newPage({viewport:{width:960,height:1290}});
 await p.goto('file://'+__dirname+'/slides.html'); await p.evaluate(()=>document.fonts.ready);
 await p.waitForTimeout(500);
 const times = mode==='test' ? [2.5,4.2,7.5,11.0,12.8,16.5,23] : Array.from({length:765},(_,i)=>i/30);
 for(let i=0;i<times.length;i++){
   await p.evaluate(t=>render(t),times[i]);
   await p.screenshot({path:`${out}/f${String(i).padStart(4,'0')}.png`,omitBackground:true});
 }
 await b.close();
})();

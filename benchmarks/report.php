<?php
declare(strict_types=1);

// Generate an offline, self-contained report. Only aggregate numeric results are embedded.
$summary = json_decode(file_get_contents($argv[1] ?? __DIR__.'/results/summary.json'), true, flags: JSON_THROW_ON_ERROR);
?>
<!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Tenant SQLite | Operational measurements</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f4f6f4;color:#172e32;font:16px/1.5 system-ui,sans-serif}main{max-width:1060px;margin:auto;padding:40px 4%}header{border-top:6px solid #047264;padding:28px 0 12px}h1,h2{line-height:1.15;letter-spacing:-.04em}h1{font-size:clamp(32px,5vw,56px);margin:15px 0}h2{font-size:23px;margin:0 0 12px}small,label{font-weight:700;color:#046f63}section{background:white;margin:16px 0;padding:24px;border:1px solid #dce4df;border-radius:12px;break-inside:avoid}p{color:#475f62;max-width:80ch}select{font:inherit;padding:6px;margin:4px;border-radius:5px;background:white;color:#123c40}label{display:inline-block;margin-right:12px}.row{display:grid;grid-template-columns:minmax(135px,29%) 1fr minmax(80px,17%);gap:10px;align-items:center;margin:10px 0;font-size:14px}.track{background:#eef2ee;height:13px;border-radius:4px}.fill{background:#007367;height:100%;border-radius:4px}.row:nth-child(even) .fill{background:#395e94}b{text-align:right;font-variant-numeric:tabular-nums}.note{font-size:14px}footer{padding:12px 0;color:#475f62} @media(max-width:520px){section{padding:14px}.row{grid-template-columns:110px 1fr 82px;gap:4px;font-size:13px}}
</style>
<main>
<header><small>NEXUS SCHOLAR / TENANT SQLITE</small><h1>Workspace performance</h1>
<p>Explore local timings for synthetic SQLite workloads. Each chart uses its own linear scale starting at zero. Lower latency is better. For throughput, higher is better.</p></header>
<section><h2>Time per operation</h2>
<label>Registry size <select id="size"><option>100</option><option selected>1000</option></select></label>
<label>Latency <select id="pct"><option value="p50">Median</option><option value="p95">p95</option><option value="p99">p99</option><option value="max">Maximum</option></select></label>
<div id="latency"></div><p class="note">Open reads and inserts reuse one file. Fresh scopes cycle through the selected population. The percentile selector also updates the worker and AI chart.</p></section>
<section><h2>Ten reads of the same row</h2><div id="scope"></div><p class="note">Median wall time per ten reads. Both arms include scope setup and cleanup. The order alternates between rounds.</p></section>
<section><h2>Sequential database maintenance</h2><div id="migration"></div><p class="note">Total seconds for the selected population. The upgrade adds one index to each empty notes table. The final pass has no pending migrations.</p></section>
<section><h2>Recovery on idle databases</h2><label>Fixture <select id="volume"><option value="1">500 notes</option><option value="10" selected>5,000 notes</option></select></label><div id="recovery"></div><p class="note">Median of five runs. Inserts, deliberate mutation and independent row digest comparisons occur outside the timers.</p></section>
<section><h2>Worker and SDK calls</h2><div id="worker"></div><p class="note">The worker consumes database jobs that insert a note. SDK timings use fixed fake replies without network or model time.</p></section>
<section><h2>SQLite write throughput</h2><div id="writers"></div><p class="note">Median aggregate writes per second across four runs. Persistent PDO writers use autocommit. The one-writer modes are controls with one file each.</p></section>
<footer>Read the accompanying evaluation for environment, correctness checks and limitations. These measurements do not establish capacity limits.</footer>
</main>
<script>
const data=<?= json_encode($summary, JSON_THROW_ON_ERROR | JSON_HEX_TAG)?>;
const el=id=>document.getElementById(id);
function bars(id,items,unit){
 const cap=Math.max(...Object.values(items));
 el(id).replaceChildren();
 for(const [name,v] of Object.entries(items)){
 const row=document.createElement('div');row.className='row';
 const title=document.createElement('span');title.textContent=name;
 const track=document.createElement('div');track.className='track';
 const fill=document.createElement('div');fill.className='fill';fill.style.width=(100*v/cap)+'%';track.append(fill);
 const number=document.createElement('b');number.textContent=v.toLocaleString('en-US',{maximumFractionDigits:unit==='ops/s'?0:3})+' '+unit;
 row.append(title,track,number);el(id).append(row);
 }}
function update(){
 const s=data.core[el('size').value].timings,p=el('pct').value;
 bars('latency',{'Provision':s.provision[p],'First migration':s.initial_migration[p],'Scope only':s.scope[p],'Scoped read':s.scoped_read[p],'Open read':s.open_read[p],'Scoped insert':s.scoped_insert[p],'Open insert':s.open_insert[p]},'ms');
 bars('scope',{'Reopen each time':data.scope.reopen.p50,'Group in one scope':data.scope.grouped.p50},'ms');
 bars('migration',{'Provision':s.provision.sum/1000,'First migration':s.initial_migration.sum/1000,'Add index':s.upgrade_batch.sum/1000,'No pending work':s.noop_batch.sum/1000},'s');
 const t=data.lifecycle[el('volume').value].timings;
 bars('recovery',{'Snapshot':t.snapshot.p50,'ZIP backup':t.zip_backup.p50,'Export':t.export.p50,'Verify export':t.verify_export.p50,'Restore snapshot':t.restore_snapshot.p50,'Import export':t.import_export.p50},'ms');
 bars('worker',{'One queued job':data.jobs[p],'Stateless fake':data.ai.stateless[p],'New conversation':data.ai.new_conversation[p],'Growing thread':data.ai.growing_thread[p]},'ms');
 const w=data.writers;
 bars('writers',{'1 writer, control A':w[1].shared.writes_per_s.median,'1 writer, control B':w[1].independent.writes_per_s.median,'4 writers, 1 file':w[4].shared.writes_per_s.median,'4 writers, 4 files':w[4].independent.writes_per_s.median},'ops/s');
}
document.querySelectorAll('select').forEach(select=>select.onchange=update);update();
</script></html>

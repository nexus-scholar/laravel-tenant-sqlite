// Each frame pairs a selected database or archive with the observable result.
const flows = [
  [
    ['alpha.sqlite','Atlas','Read alpha. Only its own project is returned.','نقرأ من ألفا فنحصل على مشروعها فقط.'],
    ['beta.sqlite','Oasis','Enter beta inside alpha. The same query reads a different file.','ندخل نطاق بيتا داخل ألفا. يقرأ الاستعلام نفسه ملفًا مختلفًا.'],
    ['alpha.sqlite','Atlas','Leave beta. The outer connection is restored automatically.','نغادر بيتا فيعود اتصال ألفا تلقائيًا.'],
    ['central','—','Leave alpha. No tenant is active. Do not query Project outside its scope.','نغادر ألفا. لا يوجد مستأجر نشط، فلا تستعلم عن المشاريع خارج النطاق.']
  ],
  [
    ['alpha.sqlite','Atlas','Start with one project in the original workspace.','نبدأ بمشروع واحد في مساحة العمل الأصلية.'],
    ['export.zip','Atlas','Export a snapshot and its manifest. Later changes will not update this archive.','نصدّر لقطة وبيانات التحقق. لن تتغير النسخة عند تعديل الأصل.'],
    ['export.zip','SHA-256 ✓','Verify the archive. Check its trusted source separately.','نتحقق من الأرشيف ونراجع مصدره بشكل مستقل.'],
    ['new-workspace.sqlite','Atlas','Import into a new file. Editing the copy leaves alpha unchanged.','نستورد ملفًا جديدًا. تعديل النسخة لا يغيّر ألفا.']
  ]
];
const operations = [
  ["run('alpha')", "run('beta')", "return → alpha", "return → app"],
  ["SELECT * FROM projects", "export('alpha')", "verify($archive)", "import('new-workspace')"]
];
document.querySelectorAll('.walk').forEach((box, i) => {
  const frames = flows[i];
  let step = 0, timer;
  box.innerHTML = '<div class="traceHead"><strong></strong><output dir="ltr"></output></div><div class="traceBody"><div class="steps"></div><div class="inspect"><dl><dt></dt><dd dir="ltr"></dd><dt></dt><dd dir="ltr"></dd></dl><p aria-live="polite"></p></div></div><div class="controls"><button></button><button></button><button></button></div>';
  const controls = box.querySelectorAll('.controls button');
  const steps = operations[i].map((operation, index) => {
    const row = document.createElement('button');
    row.dir = 'ltr';
    row.textContent = '0' + (index+1) + '   ' + operation;
    row.onclick = () => { stop(); step = index; draw(); };
    box.querySelector('.steps').append(row);
    return row;
  });
  function draw() {
    const ar = document.documentElement.lang === 'ar';
    const frame = frames[step];
    box.querySelector('strong').textContent = i
      ? (ar ? 'سجل نقل البيانات' : 'Transfer trace')
      : (ar ? 'سجل الاتصال' : 'Connection trace');
    box.querySelector('output').textContent = (step+1) + ' / ' + frames.length;
    steps.forEach((node,k) => {
      if (k === step) node.setAttribute('aria-current','step');
      else node.removeAttribute('aria-current');
    });
    const labels = box.querySelectorAll('dt');
    labels[0].textContent = i ? (ar ? 'الملف' : 'File') : (ar ? 'الاتصال النشط' : 'Active connection');
    labels[1].textContent = ar ? 'النتيجة' : 'Result';
    box.querySelectorAll('dd').forEach((el,k) => el.textContent = frame[k]);
    box.querySelector('p').textContent = frame[ar ? 3 : 2];
    const words = ar ? ['السابق',timer ? 'إيقاف' : step === 3 ? 'إعادة' : 'تشغيل','التالي'] :
      ['Back',timer ? 'Pause' : step === 3 ? 'Replay' : 'Play','Next'];
    controls.forEach((button,k) => button.textContent = words[k]);
    controls[0].disabled = step === 0;
    controls[2].disabled = step === frames.length - 1;
    box.style.setProperty('--progress', ((step+1)/frames.length*100)+'%');
  }
  function stop() { clearInterval(timer); timer = null; }
  function advance(delta) {
    step += delta;
    if (step === frames.length - 1) stop();
    draw();
  }
  controls[0].onclick = () => { stop(); advance(-1); };
  controls[2].onclick = () => { stop(); advance(1); };
  controls[1].onclick = () => {
    if (timer) stop();
    else {
      if (step === frames.length - 1) step = 0;
      timer = setInterval(() => advance(1), 4800);
    }
    draw();
  };
  document.addEventListener('visibilitychange', () => {
    if (document.hidden && timer) { stop(); draw(); }
  });
  document.getElementById('language').addEventListener('click', draw);
  draw();
});

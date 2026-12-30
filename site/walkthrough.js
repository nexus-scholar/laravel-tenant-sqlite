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
document.querySelectorAll('.walk').forEach((box, i) => {
  const frames = flows[i];
  const names = [...new Set(frames.map(f => f[0]))];
  let step = 0, timer;
  box.innerHTML = '<div class="stops" dir="ltr"></div><output dir="ltr"></output><p aria-live="polite"></p><div class="controls"><button></button><button></button><button></button></div>';
  const buttons = box.querySelectorAll('button');
  const stops = names.map(name => {
    const node = document.createElement('span');
    node.textContent = name;
    box.firstChild.append(node);
    return node;
  });
  function draw() {
    const ar = document.documentElement.lang === 'ar';
    const frame = frames[step];
    stops.forEach((node,k) => node.classList.toggle('lit', names[k] === frame[0]));
    box.querySelector('output').textContent = (step+1) + '/4   ·   ' + frame[0] + ' → ' + frame[1];
    box.querySelector('p').textContent = frame[ar ? 3 : 2];
    const words = ar ? ['السابق',timer ? 'إيقاف' : 'تشغيل','التالي'] : ['Back',timer ? 'Pause' : 'Play','Next'];
    buttons.forEach((button,k) => button.textContent = words[k]);
  }
  function stop() { clearInterval(timer); timer = null; }
  function advance(delta) { step = (step + delta + frames.length) % frames.length; draw(); }
  buttons[0].onclick = () => { stop(); advance(-1); };
  buttons[2].onclick = () => { stop(); advance(1); };
  buttons[1].onclick = () => {
    if (timer) stop();
    else {
      if (step === frames.length - 1) step = 0;
      timer = setInterval(() => {
        if (step === frames.length - 2) stop();
        advance(1);
      }, 3600);
    }
    draw();
  };
  document.getElementById('language').addEventListener('click', draw);
  draw();
});

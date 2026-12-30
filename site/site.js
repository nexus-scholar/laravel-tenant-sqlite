const get = id => document.getElementById(id);
const tabs = document.querySelectorAll('[data-id]');
const labels = document.querySelectorAll('[data-ar]');
labels.forEach(el => el.dataset.en = el.innerHTML);
const projects = {
  en: [['Soil survey', 'Forest cover'], ['Water quality', 'Rainfall atlas']],
  ar: [['مسح التربة', 'الغطاء الحرجي'], ['جودة المياه', 'أطلس الأمطار']]
};
const added = [[], []];
let active = 0;
let lang = new URLSearchParams(location.search).get('lang') === 'ar' ? 'ar' : 'en';
function render() {
  document.documentElement.lang = lang;
  document.querySelectorAll('a[data-edition]').forEach(link => {
    const url = new URL(link.href);
    if (lang === 'ar') url.searchParams.set('lang', 'ar');
    else url.searchParams.delete('lang');
    link.href = url.href;
  });
  document.querySelectorAll('a[href^="docs.html"]').forEach(link => {
    link.href = 'docs.html?lang=' + lang + link.hash;
  });
  document.querySelectorAll('[data-go-guide]').forEach(link => {
    link.href = 'https://github.com/nexus-scholar/tenancy/' +
      (lang === 'ar' ? 'blob/v1.0.0/README.ar.md' : '#readme');
  });
  get('name').placeholder = lang === 'ar' ? 'اسم المشروع' : 'Project name';
  get('name').setAttribute('aria-label', get('name').placeholder);
  get('name').setCustomValidity('');
  document.querySelector('.scene img').alt = lang === 'ar'
    ? 'يتصل تطبيق لارافيل بملفين منفصلين لأطلس والواحة'
    : 'Laravel routes queries to Atlas and Oasis in separate SQLite files';
  document.documentElement.dir = lang === 'ar' ? 'rtl' : 'ltr';
  labels.forEach(el => el.innerHTML = el.dataset[lang]);
  get('language').lang = lang === 'ar' ? 'en' : 'ar';
  get('language').textContent = lang === 'ar' ? 'English' : 'العربية';
  tabs.forEach((el,i) => el.setAttribute('aria-pressed', String(i === active)));
  const quote = document.body.classList.contains('go') ? '"' : "'";
  get('scopeName').textContent = quote + (active ? 'oasis' : 'atlas') + quote;
  document.querySelector('.sim').classList.toggle('second', active === 1);
  get('team').textContent = tabs[active].querySelector('strong').textContent;
  get('records').replaceChildren(...projects[lang][active].concat(added[active]).map(name => {
    const item = document.createElement('li');
    item.dir = 'auto';
    item.textContent = name;
    return item;
  }));
}
tabs.forEach((el,i) => el.onclick = () => { active = i; render(); });
get('addProject').onsubmit = event => {
  event.preventDefault();
  const name = get('name').value.trim();
  if (!name) {
    get('name').setCustomValidity(lang === 'ar' ? 'أدخل اسمًا للمشروع' : 'Enter a project name');
    get('name').reportValidity();
    return;
  }
  added[active].push(name);
  get('name').value = '';
  render();
  get('records').scrollTop = get('records').scrollHeight;
};
get('name').oninput = () => get('name').setCustomValidity('');
get('reset').onclick = () => {
  added.forEach(list => list.length = 0);
  active = 0;
  get('name').value = '';
  render();
};
const modes = document.querySelectorAll('[data-mode]');
modes.forEach(button => button.onclick = () => {
  const times = button.dataset.mode === 'median' ? [58.97, 8.30] : [119.95, 17.88];
  modes.forEach(el => el.setAttribute('aria-pressed', String(el === button)));
  document.querySelectorAll('.chart output').forEach((out,i) => {
    out.textContent = times[i].toFixed(2) + ' ms';
    document.querySelectorAll('.track div')[i].style.width = (times[i] / 120 * 100) + '%';
  });
});
get('language').onclick = () => {
  lang = lang === 'ar' ? 'en' : 'ar';
  render();
  history.replaceState(null, '', '?lang=' + lang + location.hash);
};
get('copy').onclick = async () => {
  const commands = get('commands');
  try {
    await navigator.clipboard.writeText(commands.textContent);
    get('copy').textContent = lang === 'ar' ? 'تم النسخ' : 'Copied';
  } catch {
    const range = document.createRange();
    range.selectNodeContents(commands);
    getSelection().removeAllRanges();
    getSelection().addRange(range);
    get('copy').textContent = lang === 'ar' ? 'انسخ يدويًا' : 'Copy manually';
  }
  setTimeout(() => get('copy').textContent = get('copy').dataset[lang], 2000);
};
render();

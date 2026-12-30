const get = id => document.getElementById(id);
const tabs = document.querySelectorAll('[data-id]');
const labels = document.querySelectorAll('[data-ar]');
labels.forEach(el => el.dataset.en = el.innerHTML);
const projects = {
  en: [['Soil survey', 'Forest cover'], ['Water quality', 'Rainfall atlas']],
  ar: [['مسح التربة', 'الغطاء الحرجي'], ['جودة المياه', 'أطلس الأمطار']]
};
let active = 0;
let lang = new URLSearchParams(location.search).get('lang') === 'ar' ? 'ar' : 'en';
function render() {
  document.documentElement.lang = lang;
  document.querySelector('nav a:last-child').href = 'docs.html?lang=' + lang;
  document.documentElement.dir = lang === 'ar' ? 'rtl' : 'ltr';
  labels.forEach(el => el.innerHTML = el.dataset[lang]);
  get('language').lang = lang === 'ar' ? 'en' : 'ar';
  get('language').textContent = lang === 'ar' ? 'English' : 'العربية';
  tabs.forEach((el,i) => el.setAttribute('aria-pressed', String(i === active)));
  get('demo').classList.toggle('second', active === 1);
  get('team').textContent = tabs[active].querySelector('strong').textContent;
  get('records').replaceChildren(...projects[lang][active].map(name => {
    const item = document.createElement('li');
    item.textContent = name;
    return item;
  }));
}
tabs.forEach((el,i) => el.onclick = () => { active = i; render(); });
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

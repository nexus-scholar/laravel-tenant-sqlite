const toggle = document.getElementById('language');
const labels = document.querySelectorAll('[data-ar]');
labels.forEach(el => el.dataset.en = el.textContent);
function applyLanguage(ar) {
  const lang = ar ? 'ar' : 'en';
  document.documentElement.lang = lang;
  document.documentElement.dir = ar ? 'rtl' : 'ltr';
  toggle.textContent = ar ? 'English' : 'العربية';
  toggle.lang = ar ? 'en' : 'ar';
  labels.forEach(el => el.textContent = el.dataset[lang]);
  document.querySelectorAll('a[href^="./"]').forEach(a => a.href = ar ? './?lang=ar' : './');
}
toggle.onclick = () => {
  applyLanguage(document.documentElement.lang !== 'ar');
  history.replaceState(null, '', '?lang=' + document.documentElement.lang + location.hash);
};
applyLanguage(new URLSearchParams(location.search).get('lang') === 'ar');

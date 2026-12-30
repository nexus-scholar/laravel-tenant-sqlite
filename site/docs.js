const toggle = document.getElementById('language');
document.querySelectorAll('.guide pre').forEach(block => {
  const bar = document.createElement('div');
  bar.className = 'codebar';
  bar.dir = 'ltr';
  bar.textContent = block.textContent.startsWith('<?php') ? 'PHP' : block.textContent.startsWith('use ') || block.textContent.startsWith('TenantDatabase') ? 'Tinker' : 'Terminal';
  const button = document.createElement('button');
  button.textContent = 'Copy';
  button.dataset.ar = 'نسخ';
  button.onclick = async () => {
    try {
      await navigator.clipboard.writeText(block.textContent);
      button.textContent = toggle.lang === 'en' ? 'تم النسخ' : 'Copied';
    } catch {
      const range = document.createRange();
      range.selectNodeContents(block);
      getSelection().removeAllRanges();
      getSelection().addRange(range);
      button.textContent = toggle.lang === 'en' ? 'انسخ يدويًا' : 'Copy manually';
    }
    setTimeout(() => button.textContent = button.dataset[document.documentElement.lang], 1800);
  };
  bar.append(button);
  block.before(bar);
});
const links = document.querySelectorAll('aside a');
function updateSection() {
  const current = [...links].reverse().find(a => document.querySelector(a.hash).getBoundingClientRect().top <= 150);
  links.forEach(a => {
    if (a === current) a.setAttribute('aria-current','location');
    else a.removeAttribute('aria-current');
  });
}
window.addEventListener('scroll', updateSection, {passive:true});
updateSection();
const labels = document.querySelectorAll('[data-ar]');
labels.forEach(el => el.dataset.en = el.textContent);
function applyLanguage(ar) {
  const lang = ar ? 'ar' : 'en';
  document.documentElement.lang = lang;
  document.querySelectorAll('a[data-edition]').forEach(link => {
    const url = new URL(link.href);
    if (lang === 'ar') url.searchParams.set('lang', 'ar');
    else url.searchParams.delete('lang');
    link.href = url.href;
  });
  document.documentElement.dir = ar ? 'rtl' : 'ltr';
  toggle.textContent = ar ? 'English' : 'العربية';
  toggle.lang = ar ? 'en' : 'ar';
  document.getElementById('try').href = 'index.html?lang=' + lang + '#demo';
  labels.forEach(el => el.textContent = el.dataset[lang]);
  document.querySelectorAll('a[href^="./"]').forEach(a => a.href = ar ? './?lang=ar' : './');
}
toggle.onclick = () => {
  applyLanguage(document.documentElement.lang !== 'ar');
  history.replaceState(null, '', '?lang=' + document.documentElement.lang + location.hash);
};
applyLanguage(new URLSearchParams(location.search).get('lang') === 'ar');

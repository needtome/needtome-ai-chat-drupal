export function pluralIndex(number, lang) {
  const n = Math.abs(Math.trunc(Number(number) || 0));
  if (lang === 'en') return n === 1 ? 0 : 1;
  const a = n % 10;
  const b = n % 100;
  return a === 1 && b !== 11 ? 0 : a >= 2 && a <= 4 && (b < 12 || b > 14) ? 1 : 2;
}

export function pluralChoose(number, line, shown, lang) {
  const forms = String(line || '').split('|');
  const selected = forms[pluralIndex(number, lang)] || forms[0] || '';
  return selected.replace(/:count/g, shown === undefined ? String(number) : String(shown));
}

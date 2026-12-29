import { localeCatalog } from './localeCatalog.ts';

type Language = 'de' | 'en' | 'fr';

export function browserLanguage(preferences: readonly string[]): Language {
  for (const preference of preferences) {
    const language = preference.toLowerCase().split(/[-_]/)[0];
    if (language === 'de' || language === 'en' || language === 'fr') {
      return language;
    }
  }
  return 'de';
}

const languages = typeof window === 'undefined' ? [] : navigator.languages || [navigator.language];
export const language = browserLanguage(languages);
export const locale = { de: 'de-DE', en: 'en', fr: 'fr-FR' }[language];

export function t(source: string, ...args: unknown[]): string {
  const values = Object.hasOwn(localeCatalog, source) ? localeCatalog[source] : undefined;
  const text =
    (language === 'en' ? values?.[0] : language === 'fr' ? values?.[1] : source) ?? source;
  return text.replace(/\{(\d+)\}/g, (match, index: string) => {
    const value = args[Number(index)];
    return typeof value === 'string' || typeof value === 'number' || typeof value === 'bigint'
      ? String(value)
      : match;
  });
}

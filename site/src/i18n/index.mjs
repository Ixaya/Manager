import { SITE } from '../config/site.mjs';
import en from './en.mjs';

const DICTIONARIES = { en };

/** UI strings for a locale. A published locale without a dictionary is a build error. */
export function ui(locale = SITE.defaultLocale) {
  const dictionary = DICTIONARIES[locale];
  if (!dictionary) {
    throw new Error(`missing i18n dictionary: src/i18n/${locale}.mjs does not exist`);
  }
  return dictionary;
}

import { afterEach, expect, it, vi } from 'vitest';
import { applyThemeMode, resolveActualMode } from './ThemeContext';

afterEach(() => {
  applyThemeMode('light');
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

it('keeps following the system after writing the dark class, including a second initial paint', () => {
  let dark = true;
  vi.spyOn(window, 'matchMedia').mockImplementation(() => ({ matches: dark } as MediaQueryList));
  applyThemeMode(resolveActualMode());
  applyThemeMode(resolveActualMode());
  expect(document.documentElement.classList.contains('dark')).toBe(true);
  dark = false;
  expect(resolveActualMode()).toBe('light');
  applyThemeMode(resolveActualMode());
  expect(document.documentElement.classList.contains('dark')).toBe(false);
  dark = true;
  expect(resolveActualMode()).toBe('dark');
});

it('preserves dark mode provided by the host', () => {
  document.documentElement.classList.add('dark');
  applyThemeMode(resolveActualMode());
  expect(resolveActualMode()).toBe('dark');
});

it('skips malformed preferences and still reads a valid encoded fallback', () => {
  vi.spyOn(document, 'cookie', 'get').mockReturnValue('xf_style_variation=%ZZ; style_variation=%61lternate');
  expect(resolveActualMode()).toBe('dark');
});

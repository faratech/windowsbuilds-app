import React, { createContext, useCallback, useEffect, useLayoutEffect, useMemo, useState } from 'react';
import { themes, type Theme } from '../styles/theme';

type ThemeMode = 'light' | 'dark' | 'system';

interface ThemeContextType {
  theme: Theme;
  themeMode: ThemeMode;
  actualMode: 'light' | 'dark';
  setThemeMode: (mode: ThemeMode) => void;
  toggleTheme: () => void;
}

const ThemeContext = createContext<ThemeContextType | undefined>(undefined);

interface ThemeProviderProps {
  children: React.ReactNode;
}

const normalizeThemeMode = (value: string | null | undefined): 'light' | 'dark' | null => {
  if (value === 'light' || value === 'dark') {
    return value;
  }

  return null;
};

// A class added by this app must not override later system preference changes.
let mirroredDark = false;

const readXfStyleVariationCookie = (): 'light' | 'dark' | null => {
  const html = document.documentElement;
  const cookiePrefix = html.getAttribute('data-cookie-prefix') || 'xf_';
  const cookies = document.cookie.split(';').map(part => part.trimStart());
  for (const name of [`${cookiePrefix}style_variation`, 'style_variation']) {
    const pair = cookies.find(part => part.startsWith(`${name}=`));
    if (!pair) continue;
    try {
      const variation = decodeURIComponent(pair.slice(name.length + 1));
      if (variation === 'alternate') return 'dark';
      if (variation === 'default') return 'light';
    } catch {
      // Ignore malformed percent escapes and try the next theme source.
    }
  }
  return null;
};

export const resolveActualMode = (): 'light' | 'dark' => {
  const html = document.documentElement;

  const colorScheme = normalizeThemeMode(html.getAttribute('data-color-scheme')?.toLowerCase());
  if (colorScheme) return colorScheme;

  const variation = html.getAttribute('data-variation')?.toLowerCase();
  if (variation === 'alternate') return 'dark';
  if (variation === 'default') return 'light';

  const variationCookie = readXfStyleVariationCookie();
  if (variationCookie) return variationCookie;

  if (html.classList.contains('litemode')) return 'light';
  if (html.classList.contains('light')) return 'light';
  if (!mirroredDark && html.classList.contains('dark')) return 'dark';

  return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
};

/**
 * Mirror the resolved mode onto <html> (the `.dark` class, CSS variables and
 * theme-color). main.tsx calls this before the first render: run only from
 * the provider's effect, it landed after the first paint and dark-mode
 * visitors got one bright light-theme frame.
 */
export function applyThemeMode(actualMode: 'light' | 'dark'): void {
  const root = document.documentElement;
  const theme = themes[actualMode];

  root.setAttribute('data-wf-theme', actualMode);
  root.style.colorScheme = actualMode;
  const dark = actualMode === 'dark';
  mirroredDark = dark && (mirroredDark || !root.classList.contains('dark'));
  root.classList.toggle('dark', dark);

  Object.entries(theme.colors).forEach(([key, value]) => {
    root.style.setProperty(`--color-${key}`, value);
  });

  Object.entries(theme.shadows).forEach(([key, value]) => {
    root.style.setProperty(`--shadow-${key}`, value);
  });

  const metaThemeColor = document.querySelector('meta[name="theme-color"]');
  if (metaThemeColor) {
    metaThemeColor.setAttribute('content', theme.colors.background);
  } else {
    const meta = document.createElement('meta');
    meta.name = 'theme-color';
    meta.content = theme.colors.background;
    document.head.appendChild(meta);
  }
}

export const ThemeProvider: React.FC<ThemeProviderProps> = ({ children }) => {
  const [themeMode, setThemeMode] = useState<ThemeMode>('system');

  const [actualMode, setActualMode] = useState<'light' | 'dark'>(() => {
    return resolveActualMode();
  });

  useEffect(() => {
    const updateActualMode = () => {
      if (themeMode === 'system') {
        setActualMode(resolveActualMode());
      } else {
        setActualMode(themeMode as 'light' | 'dark');
      }
    };

    updateActualMode();

    // Listen for system theme changes
    const mediaQuery = window.matchMedia('(prefers-color-scheme: dark)');
    const handleChange = () => {
      if (themeMode === 'system') {
        updateActualMode();
      }
    };

    // Also observe XenForo theme changes
    const mutationObserver = new MutationObserver(() => {
      if (themeMode === 'system') {
        updateActualMode();
      }
    });

    mutationObserver.observe(document.documentElement, {
      attributes: true,
      attributeFilter: ['data-variation', 'data-color-scheme', 'class']
    });

    mediaQuery.addEventListener('change', handleChange);
    return () => {
      mediaQuery.removeEventListener('change', handleChange);
      mutationObserver.disconnect();
    };
  }, [themeMode]);

  // Layout effect, not effect: a plain useEffect lands after the browser has
  // painted, so a theme change showed one frame of the old palette.
  useLayoutEffect(() => {
    applyThemeMode(actualMode);
  }, [actualMode]);

  const handleSetThemeMode = useCallback((mode: ThemeMode) => {
    setThemeMode(mode);
    localStorage.setItem('themeMode', mode);
  }, []);

  const toggleTheme = useCallback(() => {
    setThemeMode((current) => {
      const modes: ThemeMode[] = ['light', 'dark', 'system'];
      const next = modes[(modes.indexOf(current) + 1) % modes.length];
      localStorage.setItem('themeMode', next);
      return next;
    });
  }, []);

  const theme = themes[actualMode];

  const value = useMemo<ThemeContextType>(
    () => ({
      theme,
      themeMode,
      actualMode,
      setThemeMode: handleSetThemeMode,
      toggleTheme,
    }),
    [theme, themeMode, actualMode, handleSetThemeMode, toggleTheme],
  );

  return (
    <ThemeContext.Provider value={value}>
      {children}
    </ThemeContext.Provider>
  );
};

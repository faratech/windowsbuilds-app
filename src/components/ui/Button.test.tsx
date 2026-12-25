import { describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { Button } from './Button';

describe('Button', () => {
  it('includes readable dark-mode hover text colors for outline, ghost, and glass variants', () => {
    const { rerender } = render(<Button variant="outline">Close</Button>);
    expect(screen.getByRole('button', { name: 'Close' }).className).toContain('dark:hover:text-blue-300');

    rerender(<Button variant="ghost">Download</Button>);
    expect(screen.getByRole('button', { name: 'Download' }).className).toContain('dark:hover:text-white');

    rerender(<Button variant="glass">Glass</Button>);
    expect(screen.getByRole('button', { name: 'Glass' }).className).toContain('dark:hover:text-white');
  });

  it('cleans up ripple timers on unmount', () => {
    vi.useFakeTimers();
    try {
      const { unmount } = render(<Button>Click</Button>);
      fireEvent.click(screen.getByRole('button', { name: 'Click' }));
      expect(vi.getTimerCount()).toBeGreaterThan(0);
      unmount();
      expect(vi.getTimerCount()).toBe(0);
      act(() => {
        vi.runAllTimers();
      });
    } finally {
      vi.useRealTimers();
    }
  });
});

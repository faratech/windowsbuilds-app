import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import { CHANNEL_META } from '../../config/releaseChannels';
import { Badge, BuildTypeBadge, ChannelBadge } from './Badge';

describe('solid channel badges', () => {
  // The default variant's dark:bg-gray-800 survived next to bg-red-700 and won
  // in dark mode, where it is also the colour of the card behind the badge.
  it.each(Object.entries(CHANNEL_META))('%s keeps its own background in dark mode', (channel, meta) => {
    render(<BuildTypeBadge type={channel} />);
    const { className } = screen.getByLabelText(meta.aria);
    expect(className).toContain(meta.badgeClass.match(/bg-\S+/)![0]);
    expect(className).not.toContain('dark:bg-');
  });

  it('covers Edge product names too', () => {
    render(<ChannelBadge channel="Canary" />);
    const { className } = screen.getByLabelText('Canary channel');
    expect(className).toContain('bg-red-700');
    expect(className).not.toContain('dark:bg-');
  });

  it('leaves the tinted variants with their dark background', () => {
    render(<Badge variant="info">x64</Badge>);
    expect(screen.getByText('x64').className).toContain('dark:bg-cyan-950');
  });
});

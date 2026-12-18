import type React from 'react';
import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Card } from './Card';

describe('clickable Card', () => {
  it('is focusable and opens on Enter and Space', async () => {
    const user = userEvent.setup();
    const onClick = vi.fn();
    render(<Card onClick={onClick}>Build</Card>);
    const card = screen.getByRole('button', { name: 'Build' });
    card.focus();
    await user.keyboard('{Enter}');
    await user.keyboard(' ');
    expect(onClick).toHaveBeenCalledTimes(2);
  });

  it('leaves Enter on a link inside the card to the link', async () => {
    const user = userEvent.setup();
    const onClick = vi.fn();
    const onLinkKey = vi.fn((event: React.KeyboardEvent) => event.defaultPrevented);
    render(
      <Card onClick={onClick}>
        <a href="#build-page" onClick={(e) => e.stopPropagation()} onKeyDown={onLinkKey}>Build page</a>
      </Card>,
    );
    screen.getByRole('link', { name: 'Build page' }).focus();
    await user.keyboard('{Enter}');
    expect(onLinkKey).toHaveBeenCalled();
    expect(onClick).not.toHaveBeenCalled();
  });
});

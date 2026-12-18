import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import { Markdown } from './Markdown';

describe('Markdown', () => {
  it('renders bold and code as elements, with no literal markers', () => {
    const { container } = render(<Markdown text={'An **Experimental** build adds `~` navigation.'} />);
    expect(container.querySelector('strong')).toHaveTextContent('Experimental');
    expect(container.querySelector('code')).toHaveTextContent('~');
    expect(container).toHaveTextContent('An Experimental build adds ~ navigation.');
  });

  it('renders an HTTPS link that opens safely in a new tab', () => {
    render(<Markdown text="Notes ([learn.microsoft.com](https://learn.microsoft.com/x?utm_source=openai))" />);
    const link = screen.getByRole('link', { name: 'learn.microsoft.com' });
    expect(link).toHaveAttribute('href', 'https://learn.microsoft.com/x');
    expect(link).toHaveAttribute('target', '_blank');
    expect(link).toHaveAttribute('rel', 'noopener noreferrer nofollow');
  });

  it('shows a plain-HTTP link as its label only', () => {
    const { container } = render(<Markdown text="See [the notes](http://example.com/n)." />);
    expect(screen.queryByRole('link')).not.toBeInTheDocument();
    expect(container).toHaveTextContent('See the notes.');
  });

  it('never turns summary text into markup', () => {
    const { container } = render(<Markdown text={'<img src=x onerror=alert(1)> **<b>x</b>**'} />);
    expect(container.querySelector('img')).toBeNull();
    expect(container.querySelector('b')).toBeNull();
    expect(container.querySelector('strong')).toHaveTextContent('<b>x</b>');
  });

  it('renders one paragraph per blank-line block', () => {
    const { container } = render(<Markdown text={'One\n\nTwo'} />);
    expect(container.querySelectorAll('p')).toHaveLength(2);
  });
});

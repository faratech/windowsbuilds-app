import { describe, expect, it } from 'vitest';
import { cleanUrl, parseSummary, summaryPlainText } from './markdown';

// Verbatim rows from ai_build_summaries.
const EXPERIMENTAL =
  'Windows 11 build 26340.9596 is an **Experimental** preview based on version 26H2, released October 2, 2026. It adds Unicode 17.0 text support, `~` navigation in File Explorer’s address bar, Settings home performance improvements, and a Cloud Rebuild entry in Recovery settings. ([learn.microsoft.com](https://learn.microsoft.com/en-us/windows-insider/release-notes/experimental/preview-build-26340-9596))';
const HOTPATCH =
  'For the supplied **Release / 24H2** identity, build **26100.33730** is a hotpatch security update for Microsoft server operating systems. Its documented fix addresses Windows Deployment Services: `Import-WdsInstallImage` now works without administrator privileges. ([support.microsoft.com](https://support.microsoft.com/en-gb/servicing/os/hotpatch/windows-server-2025/2026/november-kb5131077-windows-server-2025-hotpatch-update?utm_source=openai))';
const OFFICE =
  'Microsoft’s Update Catalog labels the package **Current Channel (Preview)**. ([catalog.update.microsoft.com](https://www.catalog.update.microsoft.com/ScopedViewInline.aspx?updateid=189fd065-2d56-4e95-8c98-5651ad4039fc&utm_source=openai))';

describe('parseSummary', () => {
  it('returns plain text untouched', () => {
    expect(parseSummary('A summary.')).toEqual([[{ type: 'text', value: 'A summary.' }]]);
  });

  it('parses bold, code and a link', () => {
    expect(parseSummary('An **Experimental** build with `~` ([docs](https://example.com/a)).')).toEqual([
      [
        { type: 'text', value: 'An ' },
        { type: 'bold', children: [{ type: 'text', value: 'Experimental' }] },
        { type: 'text', value: ' build with ' },
        { type: 'code', value: '~' },
        { type: 'text', value: ' (' },
        { type: 'link', label: 'docs', url: 'https://example.com/a' },
        { type: 'text', value: ').' },
      ],
    ]);
  });

  it('parses a link inside bold', () => {
    expect(parseSummary('**See [KB5131077](https://support.microsoft.com/kb)**')).toEqual([
      [
        {
          type: 'bold',
          children: [
            { type: 'text', value: 'See ' },
            { type: 'link', label: 'KB5131077', url: 'https://support.microsoft.com/kb' },
          ],
        },
      ],
    ]);
  });

  it('does not treat markers inside code as bold', () => {
    expect(parseSummary('Run `dir **` then **stop**')).toEqual([
      [
        { type: 'text', value: 'Run ' },
        { type: 'code', value: 'dir **' },
        { type: 'text', value: ' then ' },
        { type: 'bold', children: [{ type: 'text', value: 'stop' }] },
      ],
    ]);
  });

  it('leaves a link that is not http(s) as the text it is', () => {
    const [para] = parseSummary('[click](javascript:alert(1)) and [x](data:text/html,hi)');
    expect(para.every((s) => s.type === 'text')).toBe(true);
  });

  it('drops markers that have no partner', () => {
    expect(parseSummary('A **dangling marker and a ` tick')).toEqual([
      [{ type: 'text', value: 'A dangling marker and a  tick' }],
    ]);
  });

  it('drops a bare URL citation but keeps a labelled one', () => {
    expect(parseSummary('Fixed. (https://example.com/x?utm_source=openai)')).toEqual([
      [{ type: 'text', value: 'Fixed.' }],
    ]);
  });

  it('splits paragraphs on blank lines and keeps single newlines as breaks', () => {
    expect(parseSummary('One\ntwo\n\n\nThree')).toEqual([
      [{ type: 'text', value: 'One' }, { type: 'break' }, { type: 'text', value: 'two' }],
      [{ type: 'text', value: 'Three' }],
    ]);
  });

  it('returns nothing for an empty summary', () => {
    expect(parseSummary('  \n\n ')).toEqual([]);
  });

  it('strips the utm_source=openai tag from link targets', () => {
    const links = [...parseSummary(HOTPATCH)[0], ...parseSummary(OFFICE)[0]].filter((s) => s.type === 'link');
    expect(links.map((l) => l.url)).toEqual([
      'https://support.microsoft.com/en-gb/servicing/os/hotpatch/windows-server-2025/2026/november-kb5131077-windows-server-2025-hotpatch-update',
      'https://www.catalog.update.microsoft.com/ScopedViewInline.aspx?updateid=189fd065-2d56-4e95-8c98-5651ad4039fc',
    ]);
  });
});

describe('cleanUrl', () => {
  it.each([
    ['https://a.example/p?utm_source=openai', 'https://a.example/p'],
    ['https://a.example/p?utm_source=openai&x=1', 'https://a.example/p?x=1'],
    ['https://a.example/p?x=1&utm_source=openai', 'https://a.example/p?x=1'],
    ['https://a.example/p?x=1&utm_source=openai&y=2', 'https://a.example/p?x=1&y=2'],
    ['https://a.example/p?utm_source=openai#top', 'https://a.example/p#top'],
    ['https://a.example/p?utm_source=openairplane', 'https://a.example/p?utm_source=openairplane'],
    ['https://a.example/p?x=1', 'https://a.example/p?x=1'],
  ])('%s', (input, expected) => {
    expect(cleanUrl(input)).toBe(expected);
  });
});

describe('summaryPlainText', () => {
  it.each([EXPERIMENTAL, HOTPATCH, OFFICE])('leaves no Markdown syntax in a stored summary', (summary) => {
    const text = summaryPlainText(summary);
    expect(text).not.toMatch(/\*\*|`|\]\(|https?:/);
    expect(text.endsWith('.')).toBe(true);
  });

  it('keeps the words and drops the citation', () => {
    expect(summaryPlainText(HOTPATCH)).toBe(
      'For the supplied Release / 24H2 identity, build 26100.33730 is a hotpatch security update for Microsoft server operating systems. Its documented fix addresses Windows Deployment Services: Import-WdsInstallImage now works without administrator privileges.',
    );
  });

  it('keeps the label of a link used in a sentence', () => {
    expect(summaryPlainText('See [the release notes](https://example.com/n) for details.')).toBe(
      'See the release notes for details.',
    );
  });

  it('returns an empty string for nothing', () => {
    expect(summaryPlainText('')).toBe('');
  });
});

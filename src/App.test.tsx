import { describe, expect, it, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import App, { queryClient } from './App';
import { apiService } from './services/api';
import type { EdgeBuild, OfficeBuild, WindowsBuild } from './types';

vi.mock('./services/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('./services/api')>();
  return {
    ...actual,
    apiService: {
      fetchWindowsBuilds: vi.fn(),
      fetchEdgeBuilds: vi.fn(),
      fetchOfficeBuilds: vi.fn(),
      fetchLines: vi.fn().mockResolvedValue([]),
      fetchBuildSummary: vi.fn().mockResolvedValue('A summary.'),
    },
  };
});

const recent = (daysAgo: number) => new Date(Date.now() - daysAgo * 86_400_000).toISOString();

const windowsBuilds: WindowsBuild[] = [
  { uuid: 'w-beta', title: 'Win11 Beta Build', arch: 'amd64', build: '26120.1', build_type: 'beta', created: recent(1) },
  { uuid: 'w-release', title: 'Win11 Release Build', arch: 'amd64', build: '26100.1', build_type: 'release', created: recent(2) },
  { uuid: 'w-canary', title: 'Win11 Canary Build', arch: 'amd64', build: '28000.1', build_type: 'canary', created: recent(3) },
];

// 4 of these are `release`, one is `beta` — mirroring the live distribution
// (113 release / 4 beta) that made the leak so visible on the Office tab.
const officeBuilds: OfficeBuild[] = [
  { id: '', title: 'M365 Current 20228', build: '20228.20050', version: '2607', channel: 'Current Channel', build_type: 'release', releaseDate: recent(1) },
  { id: '', title: 'M365 Current 20227', build: '20227.20010', version: '2606', channel: 'Current Channel', build_type: 'release', releaseDate: recent(2) },
  { id: '', title: 'M365 Monthly 20220', build: '20220.20001', version: '2605', channel: 'Monthly Enterprise', build_type: 'release', releaseDate: recent(3) },
  { id: '', title: 'M365 Preview 20230', build: '20230.20000', version: '2607', channel: 'Current Channel (Preview)', build_type: 'beta', releaseDate: recent(4) },
];

const edgeBuilds: EdgeBuild[] = [
  { Product: 'Stable', Version: '152.0.1.0', Platform: 'Windows', Architecture: 'x64', PublishedTime: recent(1), ReleaseId: 1, build_type: 'release', Artifacts: [{ ArtifactName: 'msi', Location: 'https://edge.example/a.msi' }] },
  { Product: 'Canary', Version: '153.0.1.0', Platform: 'Windows', Architecture: 'x64', PublishedTime: recent(2), ReleaseId: 2, build_type: 'canary', Artifacts: [] },
  { Product: 'Beta', Version: '152.0.0.9', Platform: 'MacOS', Architecture: 'arm64', PublishedTime: recent(3), ReleaseId: 3, build_type: 'beta', Artifacts: [] },
];

const buildCount = async (expected: number) =>
  waitFor(() => expect(screen.getByText(`${expected} builds found`)).toBeInTheDocument());

beforeEach(() => {
  queryClient.clear();
  window.history.replaceState({}, '', '/builds/windows11');
  vi.mocked(apiService.fetchWindowsBuilds).mockResolvedValue(windowsBuilds);
  vi.mocked(apiService.fetchOfficeBuilds).mockResolvedValue(officeBuilds);
  vi.mocked(apiService.fetchEdgeBuilds).mockResolvedValue(edgeBuilds);
});

afterEach(() => queryClient.clear());

describe('channel filter scoping across tabs', () => {
  it('applies the Windows channel chip to Windows builds', async () => {
    const user = userEvent.setup();
    render(<App />);
    await buildCount(3);

    await user.click(screen.getByRole('button', { name: /Beta channel build/i }));
    await buildCount(1);
    expect(await screen.findByText('Win11 Beta Build')).toBeInTheDocument();
  });

  it('does not let a Windows channel chip hide Office builds', async () => {
    const user = userEvent.setup();
    render(<App />);
    await buildCount(3);

    // Pick a channel on Windows...
    await user.click(screen.getByRole('button', { name: /Beta channel build/i }));
    await buildCount(1);

    // ...then switch to Office, where the chip bar is not even rendered.
    await user.click(screen.getByRole('tab', { name: /Microsoft 365/ }));

    // Before the fix this showed 1 of 4: `build_type !== 'beta'` was applied to
    // Office records too, with no visible control to clear it.
    await buildCount(4);
    expect(screen.queryByRole('button', { name: /Beta channel build/i })).not.toBeInTheDocument();
  });

  it('does not let a Windows channel chip hide Edge builds', async () => {
    const user = userEvent.setup();
    render(<App />);
    await buildCount(3);

    await user.click(screen.getByRole('button', { name: /Canary channel build/i }));
    await buildCount(1);

    await user.click(screen.getByRole('tab', { name: /Microsoft Edge/ }));
    // Default platform filter is Windows, so 2 of the 3 Edge builds qualify —
    // and the canary chip must not narrow that to 1.
    await buildCount(2);
  });

  it('keeps the chip selected when returning to a Windows tab', async () => {
    const user = userEvent.setup();
    render(<App />);
    await buildCount(3);

    await user.click(screen.getByRole('button', { name: /Beta channel build/i }));
    await user.click(screen.getByRole('tab', { name: /Microsoft 365/ }));
    await buildCount(4);

    await user.click(screen.getByRole('tab', { name: /Windows 11/ }));
    await buildCount(1);
    expect(screen.getByRole('button', { name: /Beta channel build/i })).toHaveAttribute('aria-pressed', 'true');
  });
});

describe('channel filter between Windows products', () => {
  it('does not carry a channel picked on Windows 11 over to Windows 10', async () => {
    vi.mocked(apiService.fetchWindowsBuilds).mockImplementation(async ({ tab }) =>
      (tab === 'windows10' ? [{ ...windowsBuilds[1], uuid: 'w10', title: 'Win10 Release Build' }] : windowsBuilds));
    const user = userEvent.setup();
    render(<App />);
    await buildCount(3);
    await user.click(screen.getByRole('button', { name: /Beta channel build/i }));
    await buildCount(1);

    // By way of Edge: the channel is held for Windows 11, not for Windows 10.
    await user.click(screen.getByRole('tab', { name: /Microsoft Edge/ }));
    await buildCount(2);
    await user.click(screen.getByRole('tab', { name: /Windows 10/ }));
    expect(await screen.findByText(/Win10 Release Build/)).toBeInTheDocument();
    expect(window.location.search).not.toContain('type=');
  });
});

describe('newest first', () => {
  it('orders by the date shown, so a relisted old build does not lead', async () => {
    vi.mocked(apiService.fetchWindowsBuilds).mockResolvedValue([
      { uuid: 'relisted', title: 'Relisted Build', arch: 'amd64', build: '17763.8027', build_type: 'release', created: recent(1), release_date: '2025-11-11' },
      { uuid: 'new', title: 'New Build', arch: 'amd64', build: '17763.9625', build_type: 'release', created: recent(5) },
    ]);
    window.history.replaceState({}, '', '/builds/windowsserver?view=grid&sort=date-desc');
    render(<App />);
    await buildCount(2);
    const titles = (await screen.findAllByText(/^(Relisted|New) Build$/)).map((element) => element.textContent);
    expect(titles).toEqual(['New Build', 'Relisted Build']);
  });
});

describe('date range coherence', () => {
  it('disables the year select while a rolling window is active', async () => {
    render(<App />);
    await buildCount(3);

    const year = screen.getByLabelText('Filter by year');
    expect(year).toBeDisabled();
    expect(year).toHaveValue('All');
  });

  it('re-enables the year select for a calendar month, and never sends both', async () => {
    const user = userEvent.setup();
    render(<App />);
    await buildCount(3);

    await user.selectOptions(screen.getByLabelText('Filter by date range'), 'July');
    const year = screen.getByLabelText('Filter by year');
    expect(year).toBeEnabled();

    await user.selectOptions(year, '2026');
    await waitFor(() => {
      const call = vi.mocked(apiService.fetchWindowsBuilds).mock.calls.at(-1);
      expect(call?.[0].date).toEqual({ mode: 'calendar', month: 'July', year: '2026' });
    });

    // Back to rolling: the year is dropped, not silently combined.
    await user.selectOptions(screen.getByLabelText('Filter by date range'), 'Last 30 Days');
    await waitFor(() => {
      const call = vi.mocked(apiService.fetchWindowsBuilds).mock.calls.at(-1);
      expect(call?.[0].date).toEqual({ mode: 'rolling', days: 30 });
    });
  });
});

describe('network traffic', () => {
  it('does not refetch when a client-only filter changes', async () => {
    const user = userEvent.setup();
    render(<App />);
    await buildCount(3);

    const before = vi.mocked(apiService.fetchWindowsBuilds).mock.calls.length;

    // Sort applies to the grid/list views; the timeline is always newest-first.
    await user.click(screen.getByRole('button', { name: 'List' }));
    await user.selectOptions(screen.getByLabelText('Sort builds'), 'date-asc');
    await user.type(screen.getByLabelText('Search builds'), 'Beta');
    await user.click(screen.getByRole('button', { name: /Beta channel build/i }));

    await waitFor(() => expect(screen.getByText('1 builds found')).toBeInTheDocument());
    // Sort order, search text and the channel chip are all resolved locally.
    expect(vi.mocked(apiService.fetchWindowsBuilds).mock.calls.length).toBe(before);
  });

  it('does refetch when a server-side parameter changes', async () => {
    const user = userEvent.setup();
    render(<App />);
    await buildCount(3);

    const before = vi.mocked(apiService.fetchWindowsBuilds).mock.calls.length;
    await user.selectOptions(screen.getByLabelText('Filter by architecture'), 'arm64');

    await waitFor(() =>
      expect(vi.mocked(apiService.fetchWindowsBuilds).mock.calls.length).toBeGreaterThan(before));
  });
});

describe('error handling', () => {
  it('reports a backend error instead of showing an empty state', async () => {
    vi.mocked(apiService.fetchWindowsBuilds).mockRejectedValue(new Error('Failed to fetch data'));
    render(<App />);

    const alert = await screen.findByRole('alert', {}, { timeout: 5000 });
    expect(within(alert).getByText('Failed to fetch data')).toBeInTheDocument();
    expect(screen.queryByText('No builds found')).not.toBeInTheDocument();
  });
});

describe('tab navigation', () => {
  it.each([
    ['/builds/', 'Microsoft Builds Tracker', ''],
    ['/builds/windows11/24h2/', 'Windows 11 24H2 builds', '24H2'],
  ])('restores the server page and its search filter at %s', async (path, title, tag) => {
    window.history.replaceState(null, '', path);
    const container = document.createElement('div');
    container.id = 'windows-builds-root';
    container.dataset.section = 'windows11';
    document.body.appendChild(container);
    const canonical = document.createElement('link');
    canonical.rel = 'canonical';
    canonical.href = 'https://windowsforum.com' + path;
    document.head.querySelector('link[rel="canonical"]')?.remove();
    document.head.appendChild(canonical);
    document.title = title;
    const user = userEvent.setup();
    try {
      render(<App />, { container });
      expect(canonical.href).toBe('https://windowsforum.com' + path);
      expect(document.title).toBe(title);
      expect(screen.getByRole('searchbox')).toHaveValue(tag);
      await user.click(screen.getByRole('tab', { name: /Microsoft Edge/ }));
      expect(canonical.href).toBe('https://windowsforum.com/builds/edge/');
      expect(screen.getByRole('searchbox')).toHaveValue('');
      window.history.back();
      await waitFor(() => expect(canonical.href).toBe('https://windowsforum.com' + path));
      expect(document.title).toBe(title);
      expect(screen.getByRole('searchbox')).toHaveValue(tag);
      expect(window.location.search).toBe('');
    } finally {
      canonical.remove();
    }
  });

  it('follows the URL, not the mount point, on a history entry with no state', async () => {
    const container = document.createElement('div');
    container.id = 'windows-builds-root';
    container.dataset.section = 'windows11';
    document.body.appendChild(container);
    try {
      render(<App />, { container });
      await buildCount(3);
      // An in-page link (#wf-channels-heading) leaves an entry like this one.
      window.history.pushState(null, '', '/builds/edge/#wf-channels-heading');
      window.dispatchEvent(new PopStateEvent('popstate', { state: null }));
      await waitFor(() =>
        expect(screen.getByRole('tab', { name: /Microsoft Edge/ })).toHaveAttribute('aria-selected', 'true'));
      expect(window.location.hash).toBe('#wf-channels-heading');
    } finally {
      container.remove();
    }
  });

  it('does not add the default sort to the URL when landing on Edge', async () => {
    window.history.replaceState({}, '', '/builds/edge/');
    render(<App />);
    await waitFor(() =>
      expect(screen.getByRole('tab', { name: /Microsoft Edge/ })).toHaveAttribute('aria-selected', 'true'));
    await waitFor(() => expect(apiService.fetchEdgeBuilds).toHaveBeenCalled());
    expect(window.location.search).toBe('');
  });

  it('drops a ?year= the year select does not offer', async () => {
    window.history.replaceState({}, '', '/builds/windows11/?month=All&year=2001');
    render(<App />);
    await buildCount(3);
    expect(screen.getByLabelText('Filter by year')).toHaveValue('All');
    expect(window.location.search).toBe('?month=All');
  });

  it('exposes one selected tab and its associated panel', async () => {
    render(<App />);
    await buildCount(3);

    const tabs = screen.getAllByRole('tab');
    expect(tabs).toHaveLength(5);
    expect(screen.getByRole('tab', { name: /Windows 11/ })).toHaveAttribute('aria-selected', 'true');
    expect(screen.getByRole('tab', { name: /Windows 11/ })).toHaveAttribute('aria-controls', 'product-panel');
    expect(screen.getByRole('tab', { name: /Microsoft 365/ })).toHaveAttribute('aria-selected', 'false');

    const panel = screen.getByRole('tabpanel');
    expect(panel).toHaveAttribute('id', 'product-panel');
    expect(panel).toHaveAttribute('aria-labelledby', 'product-tab-windows11');
  });

  it('supports arrow, Home, and End keyboard navigation', async () => {
    const user = userEvent.setup();
    render(<App />);
    await buildCount(3);

    const windows11 = screen.getByRole('tab', { name: /Windows 11/ });
    windows11.focus();

    await user.keyboard('{ArrowRight}');
    expect(screen.getByRole('tab', { name: /Windows 10/ })).toHaveFocus();
    expect(screen.getByRole('tab', { name: /Windows 10/ })).toHaveAttribute('aria-selected', 'true');

    await user.keyboard('{End}');
    expect(screen.getByRole('tab', { name: /Microsoft 365/ })).toHaveFocus();
    expect(screen.getByRole('tab', { name: /Microsoft 365/ })).toHaveAttribute('aria-selected', 'true');

    await user.keyboard('{Home}');
    expect(windows11).toHaveFocus();
    expect(windows11).toHaveAttribute('aria-selected', 'true');
  });

  it('ignores a click on the already-active tab instead of pushing history', async () => {
    const user = userEvent.setup();
    const pushState = vi.spyOn(window.history, 'pushState');
    render(<App />);
    await buildCount(3);

    await user.click(screen.getByRole('tab', { name: /Windows 11/ }));
    expect(pushState).not.toHaveBeenCalled();

    await user.click(screen.getByRole('tab', { name: /Microsoft 365/ }));
    expect(pushState).toHaveBeenCalledTimes(1);
  });

  it('closes an open build modal when the tab changes', async () => {
    const user = userEvent.setup();
    render(<App />);
    await buildCount(3);

    const detailButtons = await screen.findAllByRole('button', { name: /View details for/i });
    await user.click(detailButtons[0]);
    expect(await screen.findByRole('dialog')).toBeInTheDocument();

    // The tab bar sits behind an inert overlay, so drive the change the way a
    // browser back-navigation would.
    await user.keyboard('{Escape}');
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

    await user.click(screen.getByRole('tab', { name: /Microsoft 365/ }));
    await buildCount(4);
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  });
});

describe('build summaries', () => {
  const summary =
    'Build 26120.1 is a **Beta** build that fixes `winget`. ([learn.microsoft.com](https://learn.microsoft.com/notes?utm_source=openai))';

  it('shows formatted text, not Markdown syntax, on the card and in the modal', async () => {
    vi.mocked(apiService.fetchWindowsBuilds).mockResolvedValue([{ ...windowsBuilds[0], summary }]);
    const user = userEvent.setup();
    render(<App />);
    await buildCount(1);

    // Every view's preview is plain text with the citation dropped: the
    // default timeline, then the grid cards. (List rows show no summary.)
    const preview = 'Build 26120.1 is a Beta build that fixes winget.';
    const root = document.body;
    expect(screen.getByText(preview)).toBeInTheDocument();
    expect(root).not.toHaveTextContent(/\*\*|\]\(/);
    for (const view of ['Grid', 'List']) {
      await user.click(within(screen.getByRole('group', { name: 'View' })).getByRole('button', { name: view }));
      expect(root).not.toHaveTextContent(/\*\*|\]\(/);
      if (view === 'Grid') expect(screen.getByText(preview)).toBeInTheDocument();
    }
    await user.click(within(screen.getByRole('group', { name: 'View' })).getByRole('button', { name: 'Grid' }));

    await user.click((await screen.findAllByRole('button', { name: /View details for/i }))[0]);
    const dialog = await screen.findByRole('dialog');
    expect(dialog).not.toHaveTextContent(/\*\*|`|\]\(/);
    expect(within(dialog).getByText('Beta', { selector: 'strong' })).toBeInTheDocument();
    expect(within(dialog).getByText('winget', { selector: 'code' })).toBeInTheDocument();
    expect(within(dialog).getByRole('link', { name: 'learn.microsoft.com' })).toHaveAttribute(
      'href',
      'https://learn.microsoft.com/notes',
    );
  });
});

describe('office downloads', () => {
  it('offers one Download Center link and no per-build download buttons', async () => {
    const user = userEvent.setup();
    render(<App />);
    await buildCount(3);

    await user.click(screen.getByRole('tab', { name: /Microsoft 365/ }));
    await buildCount(4);

    expect(screen.getByRole('link', { name: /Microsoft 365 Download Center/i }))
      .toHaveAttribute('href', 'https://www.microsoft.com/en-us/download/office');
    expect(screen.queryByRole('button', { name: /^Download/ })).not.toBeInTheDocument();
  });
});

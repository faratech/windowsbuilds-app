import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import type { WindowsBuild } from '../types';
import { GuidePanel } from './GuidePanel';

const win = (build: string, title: string, created: string, extra: Partial<WindowsBuild> = {}): WindowsBuild => ({
  uuid: build, title, build, build_number: build, arch: 'amd64', build_type: 'release', created, ...extra,
});

describe('GuidePanel', () => {
  it('names the newest OS build per channel, never a newer .NET or setup package', () => {
    render(<GuidePanel tab="windows11" builds={[
      win('28000.9366', '.NET Framework Security Update for Windows 11 - KB5137297 (28000.9366)', '2026-12-15T10:00:00', { kind: 'dotnet' }),
      win('26100.9544', 'Critical OOBE Update for Windows 11 - KB5128942 (26100.9544)', '2026-12-14T10:00:00', { kind: 'cumulative' }),
      win('26200.3784', 'Windows 11, version 25H2 (26200.3784)', '2026-12-12T10:00:00'),
    ]} />);
    expect(screen.getByText('26200.3784')).toBeInTheDocument();
    expect(screen.queryByText('28000.9366')).not.toBeInTheDocument();
    expect(screen.queryByText('26100.9544')).not.toBeInTheDocument();
  });
});

import { describe, expect, it } from 'vitest';
import { summaryIdentity } from './summaryIdentity';
import type { EdgeBuild, OfficeBuild, WindowsBuild } from '../types';

const office = (extra: Partial<OfficeBuild>): OfficeBuild => ({
  title: 'Microsoft 365 Current', version: '2607', channel: 'Current Channel (Preview)', ...extra,
});

describe('summaryIdentity', () => {
  it('keys an Office record by its build', () => {
    expect(summaryIdentity(office({ build: '20228.20050' }))?.uuid).toBe('Current_Channel_(Preview)_20228.20050');
  });

  it('keys an Office record that only carries build_number by that number', () => {
    expect(summaryIdentity(office({ build_number: '20301.20010' }))?.uuid).toBe('Current_Channel_(Preview)_20301.20010');
  });

  it('prefers build when both are present', () => {
    expect(summaryIdentity(office({ build: '1.2', build_number: '3.4' }))?.uuid).toBe('Current_Channel_(Preview)_1.2');
  });

  it('gives no identity to an Office record without a build number, never a channel-wide key', () => {
    expect(summaryIdentity(office({}))).toBeNull();
    expect(summaryIdentity(office({ build: '', build_number: '' }))).toBeNull();
  });

  it('keeps the Windows and Edge identities', () => {
    const windows: WindowsBuild = {
      uuid: 'ac945022-cfbe-44e9-9859-bdc079cc6d45', title: 'Windows 11 Insider Preview',
      arch: 'amd64', build: '28120.2387', created: '2026-07-07T07:46:49',
    };
    const edge: EdgeBuild = {
      Product: 'Canary', Version: '152.0.4146.0', Platform: 'Windows', Architecture: 'x86',
      PublishedTime: '2026-07-09T20:15:00', ReleaseId: 124029, Artifacts: [],
    };
    expect(summaryIdentity(windows)?.uuid).toBe('ac945022-cfbe-44e9-9859-bdc079cc6d45');
    expect(summaryIdentity(edge)?.uuid).toBe('124029');
    expect(summaryIdentity({ ...edge, ReleaseId: undefined } as unknown as EdgeBuild)?.uuid)
      .toBe('Canary_Windows_x86_152.0.4146.0');
  });
});

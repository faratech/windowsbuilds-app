import { describe, expect, it } from 'vitest';
import type { WindowsBuild } from '../types';
import { buildTime, releaseTime } from './buildRecord';

describe('releaseTime', () => {
  // Server 2019 build from November 2025 that UUP Dump listed again a year later.
  const relisted: WindowsBuild = {
    uuid: 'relisted', title: 'Cumulative Update for Windows Server 2019 (1809) (17763.8027)', build: '17763.8027',
    arch: 'amd64', build_type: 'release', created: '2026-11-27T08:00:00', release_date: '2025-11-11',
  };

  it('follows the date on screen, not the day the feed listed the build', () => {
    expect(releaseTime(relisted)).toBe(Date.parse('2025-11-11T00:00:00Z'));
    expect(buildTime(relisted)).toBe(Date.parse('2026-11-27T08:00:00Z'));
  });

  it('falls back to the feed timestamp when Microsoft gives no date', () => {
    expect(releaseTime({ ...relisted, release_date: null })).toBe(buildTime(relisted));
  });
});

import { isEdgeBuild, isOfficeBuild, isWindowsBuild, type BuildRecord } from './typeGuards';

/**
 * Stable identity used as the summary cache key on the backend. It must match
 * the key the backend's own summary job stores, or a build never finds its summary.
 *
 * Office records come in two shapes: one carries `build`, the other
 * `build_number`. A record with neither has no identity: a key made of the
 * channel alone would show one build's summary for every build in that channel.
 */
export function summaryIdentity(build: BuildRecord): { uuid: string; title: string } | null {
  if (isWindowsBuild(build)) {
    return { uuid: build.uuid, title: build.title || 'Windows Build' };
  }
  if (isEdgeBuild(build)) {
    const uuid = build.ReleaseId
      ? String(build.ReleaseId)
      : `${build.Product}_${build.Platform}_${build.Architecture}_${build.Version}`;
    return { uuid, title: `Microsoft Edge ${build.Product || ''} ${build.Version || ''}`.trim() };
  }
  if (isOfficeBuild(build)) {
    const number = build.build || build.build_number;
    if (!number) return null;
    const uuid = `${build.channel.replace(/\s+/g, '_')}_${number}`;
    return { uuid, title: build.title || build.name || 'Office 365 Build' };
  }
  return null;
}

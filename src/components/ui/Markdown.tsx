import React, { useMemo } from 'react';
import { parseSummary, type Segment } from '../../utils/markdown';
import { isSafeExternalUrl } from '../../utils/downloads';
import { cn } from '../../utils/cn';

const renderSegments = (segments: Segment[], prefix: string): React.ReactNode =>
  segments.map((segment, i) => {
    const key = `${prefix}-${i}-${segment.type}`;
    switch (segment.type) {
      case 'text':
        return <React.Fragment key={key}>{segment.value}</React.Fragment>;
      case 'break':
        return <br key={key} />;
      case 'code':
        return (
          <code
            key={key}
            className="rounded bg-gray-100 dark:bg-gray-700 px-1 py-0.5 font-mono text-[0.9em]"
          >
            {segment.value}
          </code>
        );
      case 'bold':
        return <strong key={key} className="font-semibold">{renderSegments(segment.children, key)}</strong>;
      case 'link':
        // Summary links are model output: the same HTTPS-only rule as
        // openExternal(), on a real anchor so it keeps keyboard and
        // middle-click behaviour. The forum's unlayered "a" rule outranks
        // layered utilities, so the underline that marks it as a link in
        // running text has to be important.
        return isSafeExternalUrl(segment.url) ? (
          <a
            key={key}
            href={segment.url}
            target="_blank"
            rel="noopener noreferrer nofollow"
            className="text-blue-700 dark:text-blue-300 hover:text-blue-800 dark:hover:text-blue-200 underline! underline-offset-2 break-words"
          >
            {segment.label}
          </a>
        ) : (
          <React.Fragment key={key}>{segment.label}</React.Fragment>
        );
    }
  });

interface MarkdownProps {
  text: string;
  className?: string;
}

/** Inline Markdown (bold, code, links) as elements. See utils/markdown.ts. */
export const Markdown: React.FC<MarkdownProps> = ({ text, className }) => {
  const paragraphs = useMemo(() => parseSummary(text), [text]);
  return (
    <div className={cn('space-y-3', className)}>
      {paragraphs.map((paragraph, i) => {
        const key = `p-${i}-${paragraph[0]?.type ?? 'empty'}`;
        return <p key={key}>{renderSegments(paragraph, key)}</p>;
      })}
    </div>
  );
};

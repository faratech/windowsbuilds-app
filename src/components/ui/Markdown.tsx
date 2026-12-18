import React from 'react';
import { parseSummary, type Segment } from '../../utils/markdown';
import { isSafeExternalUrl } from '../../utils/downloads';
import { cn } from '../../utils/cn';

const renderSegments = (segments: Segment[]): React.ReactNode =>
  segments.map((segment, i) => {
    switch (segment.type) {
      case 'text':
        return <React.Fragment key={i}>{segment.value}</React.Fragment>;
      case 'break':
        return <br key={i} />;
      case 'code':
        return (
          <code
            key={i}
            className="rounded bg-gray-100 dark:bg-gray-700 px-1 py-0.5 font-mono text-[0.9em]"
          >
            {segment.value}
          </code>
        );
      case 'bold':
        return <strong key={i} className="font-semibold">{renderSegments(segment.children)}</strong>;
      case 'link':
        // Summary links are model output: the same HTTPS-only rule as
        // openExternal(), on a real anchor so it keeps keyboard and
        // middle-click behaviour. The forum's unlayered "a" rule outranks
        // layered utilities, so the underline that marks it as a link in
        // running text has to be important.
        return isSafeExternalUrl(segment.url) ? (
          <a
            key={i}
            href={segment.url}
            target="_blank"
            rel="noopener noreferrer nofollow"
            className="underline! underline-offset-2 break-words"
          >
            {segment.label}
          </a>
        ) : (
          <React.Fragment key={i}>{segment.label}</React.Fragment>
        );
    }
  });

interface MarkdownProps {
  text: string;
  className?: string;
}

/** Inline Markdown (bold, code, links) as elements. See utils/markdown.ts. */
export const Markdown: React.FC<MarkdownProps> = ({ text, className }) => (
  <div className={cn('space-y-3', className)}>
    {parseSummary(text).map((paragraph, i) => (
      <p key={i}>{renderSegments(paragraph)}</p>
    ))}
  </div>
);

// AI build summaries arrive as text with a little inline Markdown. Across the
// whole stored corpus that is exactly three constructs: **bold**, `code` and
// [label](https://...) links, the last mostly as a trailing citation in
// parentheses. This parses those into segments so components render elements,
// never HTML strings. Anything else is left as the text it is.

export type Segment =
  | { type: 'text'; value: string }
  | { type: 'code'; value: string }
  | { type: 'bold'; children: Segment[] }
  | { type: 'link'; label: string; url: string }
  | { type: 'break' };

export type Paragraph = Segment[];

// code | bold | link. Mirrored in Builds::summaryToHtml() and the inline script
// of the windowsbuilds_build template; change all three together.
const INLINE = /`([^`\n]+)`|\*\*(?=\S)([\s\S]+?)\*\*|\[([^\]\n]{1,200})\]\((https?:\/\/[^\s)]+)\)/g;
// A citation whose label was lost leaves "(https://...)" behind.
const BARE_URL = /\s*\(https?:\/\/[^\s)]*\)/g;
// A whole citation: " ([label](https://...))".
const CITATION = /\s*\(\s*\[[^\]\n]{1,200}\]\(https?:\/\/[^\s)]+\)\s*\)/g;
// Markers with no partner would otherwise be shown literally.
const STRAY = /\*\*|`/g;

/** The model's search tool tags every link it cites; the tag is noise to a reader. */
export function cleanUrl(url: string): string {
  return url.replace(/([?&])utm_source=openai(?:&|(?=#)|$)/, (match, lead: string) =>
    match.endsWith('&') ? lead : '',
  );
}

function pushText(out: Segment[], raw: string): void {
  const lines = raw.replace(BARE_URL, '').replace(STRAY, '').split('\n');
  lines.forEach((line, i) => {
    if (i > 0) out.push({ type: 'break' });
    if (line) out.push({ type: 'text', value: line });
  });
}

function parseInline(text: string): Segment[] {
  const out: Segment[] = [];
  const re = new RegExp(INLINE.source, 'g');
  let last = 0;
  let m: RegExpExecArray | null;
  while ((m = re.exec(text)) !== null) {
    pushText(out, text.slice(last, m.index));
    if (m[1] !== undefined) {
      out.push({ type: 'code', value: m[1] });
    } else if (m[2] !== undefined) {
      out.push({ type: 'bold', children: parseInline(m[2]) });
    } else {
      out.push({ type: 'link', label: m[3].replace(STRAY, ''), url: cleanUrl(m[4]) });
    }
    last = m.index + m[0].length;
  }
  pushText(out, text.slice(last));
  return out;
}

/** Blank lines separate paragraphs; a single newline is a line break. */
export function parseSummary(text: string): Paragraph[] {
  return text
    .trim()
    .split(/\n\s*\n/)
    .map((para) => parseInline(para.trim()))
    .filter((para) => para.length > 0);
}

function flatten(segments: Segment[]): string {
  return segments
    .map((s) => {
      switch (s.type) {
        case 'text':
        case 'code':
          return s.value;
        case 'bold':
          return flatten(s.children);
        case 'link':
          return s.label;
        case 'break':
          return ' ';
      }
    })
    .join('');
}

/**
 * The summary as one line of plain text, citations dropped: for a clamped
 * preview, where a link cannot be followed and the source would use up the
 * two lines the sentence needs.
 */
export function summaryPlainText(text: string): string {
  return parseSummary(text.replace(CITATION, ''))
    .map(flatten)
    .join(' ')
    .replace(/\s+/g, ' ')
    .trim();
}

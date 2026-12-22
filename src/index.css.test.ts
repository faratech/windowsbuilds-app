import tailwind from '@tailwindcss/postcss';
import postcss, { type AtRule, type Rule } from 'postcss';
import { beforeAll, describe, expect, it } from 'vitest';

const SCOPE = ':where(#windows-builds-root, .wf-modal-layer)';

/** Every rule in the compiled stylesheet, with nesting resolved to one selector. */
let rules: { selector: string; layer: string | undefined; css: string }[];

beforeAll(async () => {
  const { root } = await postcss([tailwind({ optimize: { minify: false } })])
    .process('@import "./index.css";', { from: 'src/test.css' });
  rules = [];
  root.walkRules((rule: Rule) => {
    let layer: string | undefined;
    for (let node = rule.parent; node && node.type !== 'root'; node = node.parent as typeof node) {
      if (node.type === 'atrule' && (node as AtRule).name === 'layer') layer = (node as AtRule).params;
    }
    rules.push({ selector: rule.selector, layer, css: rule.toString() });
  });
});

const find = (selector: string) => rules.filter((rule) => rule.selector === selector);

// Forum CSS is unlayered, and unlayered rules beat anything in an @layer (#41).
describe('stylesheet on a forum page', () => {
  it.each(['.bg-white', '.text-blue-700', '.overflow-hidden'])('keeps %s out of a layer and inside the app', (name) => {
    expect(find(`${SCOPE} ${name}`)).toMatchObject([{ layer: undefined }]);
    expect(find(name)).toEqual([]);
  });

  it('keeps outline icons unfilled', () => {
    expect(find(`${SCOPE} [fill="none"]`)[0]).toMatchObject({ layer: undefined, css: expect.stringContaining('fill: none') });
  });

  it('keeps the reset in a layer, so space-y-* still beats its zero margin', () => {
    expect(rules.find((rule) => rule.css.includes('margin: 0;') && rule.css.includes('box-sizing'))?.layer).toBe('base');
    expect(rules.find((rule) => rule.selector.includes('.space-y-4'))?.layer).toBeUndefined();
  });
});

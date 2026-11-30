import { describe, it, expect } from 'vitest';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';

const roots = [join(__dirname, '../../../resources/js'), join(__dirname, '../../../frontend/src')];

function sources(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) return sources(path);
        return /\.jsx?$/.test(name) ? [path] : [];
    });
}

/*
 * A grid with columns only from a breakpoint up ("grid md:grid-cols-2") has,
 * on a phone, one implicit `auto` column. An auto column grows to the widest
 * thing in it that won't wrap (a truncated label, a long title), and the
 * cards in it run off the screen. Give it its phone column too:
 * "grid grid-cols-1 md:grid-cols-2" (grid-cols-1 is minmax(0, 1fr)).
 */
describe('responsive grids', () => {
    it('set their phone column when they set columns at a breakpoint', () => {
        const offenders = roots.flatMap(sources).flatMap((file) =>
            readFileSync(file, 'utf8').split('\n').flatMap((line, i) =>
                [...line.matchAll(/className=(?:"([^"]*)"|\{`([^`]*)`\})/g)]
                    .map((m) => (m[1] ?? m[2]).split(/\s+/))
                    .filter((classes) => classes.includes('grid')
                        && classes.some((c) => /^[\w-]+:grid-cols-/.test(c))
                        && !classes.some((c) => c.startsWith('grid-cols-')))
                    .map(() => `${relative(join(__dirname, '../../..'), file)}:${i + 1}`)));
        expect(offenders).toEqual([]);
    });
});

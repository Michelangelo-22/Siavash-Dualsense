#!/usr/bin/env python3
"""Builds the Vazirmatn subset the Persian page loads.

The whole variable font is 109 KB, but the page only ever draws the characters its own copy uses
(Persian letters, digits and the Latin words inside the text). The subset keeps the wght axis, so
every weight still interpolates; it only drops the glyphs nothing asks for.

The characters come from the sources, not from a built page: index.php and every PHP file under
includes/ (the language strings live in includes/lang/). A rebuild is needed after any Persian copy
change; tools/check-font.php fails the build when the text asks for a character the subset lacks, so
a forgotten rebuild cannot reach the site.

  python tools/build-font-subset.py     # writes assets/fonts/Vazirmatn-subset.woff2 + .json

Needs fonttools and brotli:  python -m pip install fonttools brotli
"""
import hashlib
import json
import pathlib
import sys

from fontTools import subset
from fontTools.ttLib import TTFont

ROOT = pathlib.Path(__file__).resolve().parent.parent
MASTER = ROOT / 'assets/fonts/Vazirmatn[wght].woff2'
OUTPUT = ROOT / 'assets/fonts/Vazirmatn-subset.woff2'
MANIFEST = ROOT / 'assets/fonts/Vazirmatn-subset.json'

# Always kept, even when no source file currently contains them: printable ASCII, the spaces and
# marks Persian text is punctuated with, and the Persian digits. Without this a page that happens to
# use no digits today would ship without them and fall back to a system font the moment one is added.
BASELINE = (
    set(range(0x20, 0x7F))
    | {0x00A0, 0x00AB, 0x00BB}                 # no-break space, « »
    | {0x060C, 0x061B, 0x061F, 0x0640}         # ، ؛ ؟ ـ
    | set(range(0x200C, 0x2010))               # ZWNJ, ZWJ, LRM, RLM
    | set(range(0x2010, 0x2028))               # dashes, quotes, ellipsis, spaces
    | set(range(0x06F0, 0x06FA))               # ۰-۹
)


def sources():
    yield ROOT / 'index.php'
    for path in sorted((ROOT / 'includes').rglob('*.php')):
        yield path


def text_codepoints():
    """Every codepoint the page's own text can draw, with one place that asks for it."""
    used = {}
    for path in sources():
        if not path.is_file():
            continue
        rel = path.relative_to(ROOT).as_posix()
        for number, line in enumerate(path.read_text(encoding='utf-8').splitlines(), 1):
            for char in line:
                cp = ord(char)
                # Tabs and other controls are indentation and line endings, not glyphs the page draws;
                # a CRLF checkout would otherwise ask the subset for U+000D.
                if cp < 0x20 or cp == 0x7F:
                    continue
                if cp not in used:
                    used[cp] = f'{rel}:{number}'
    return used


def main():
    if not MASTER.is_file():
        sys.exit(f'master font not found: {MASTER.relative_to(ROOT).as_posix()}')

    master = TTFont(MASTER)
    available = set(master.getBestCmap().keys())
    used = text_codepoints()

    # A character the master has no glyph for can never be in the subset; say so now rather than
    # shipping a page that silently draws it in the fallback font.
    uncovered = {cp: where for cp, where in used.items() if cp not in available}
    if uncovered:
        for cp, where in sorted(uncovered.items()):
            print(f'no glyph in the master font: U+{cp:04X} ({chr(cp)}) used in {where}', file=sys.stderr)
        sys.exit('the master font cannot cover this text; use different characters or another font')

    wanted = sorted((BASELINE | set(used)) & available)
    options = subset.Options()
    options.flavor = 'woff2'
    options.layout_features = ['*']  # Arabic joining (init/medi/fina), ligatures, marks, kerning
    options.hinting = True
    font = subset.load_font(str(MASTER), options)
    subsetter = subset.Subsetter(options=options)
    subsetter.populate(unicodes=wanted)
    subsetter.subset(font)
    subset.save_font(font, str(OUTPUT), options)

    # Read the written file back: the manifest has to describe the font that actually ships, not the
    # one we meant to write. tools/check-font.php then re-checks these bytes by hash.
    shipped = set(TTFont(OUTPUT).getBestCmap().keys())
    absent = sorted(set(wanted) - shipped)
    if absent:
        sys.exit('the saved subset is missing ' + ', '.join(f'U+{cp:04X}' for cp in absent))

    axes = [axis.axisTag for axis in font['fvar'].axes] if 'fvar' in font else []
    MANIFEST.write_text(
        json.dumps(
            {
                'generated_by': 'tools/build-font-subset.py',
                'master': MASTER.name,
                'subset_sha256': hashlib.sha256(OUTPUT.read_bytes()).hexdigest(),
                'subset_bytes': OUTPUT.stat().st_size,
                'codepoints_sha256': hashlib.sha256(','.join(f'{cp:04X}' for cp in wanted).encode()).hexdigest(),
                'codepoints': [f'{cp:04X}' for cp in wanted],
            },
            indent=2,
        )
        + '\n',
        encoding='utf-8',
    )

    before, after = MASTER.stat().st_size, OUTPUT.stat().st_size
    print(f'{MASTER.name}: {before / 1024:.1f} KB')
    print(f'{OUTPUT.name}: {after / 1024:.1f} KB  ({(after - before) / 1024:+.1f} KB, '
          f'{100 - after * 100 / before:.0f}% smaller)')
    print(f'{len(wanted)} codepoints ({len(shipped)} in the saved font), weights kept: {",".join(axes) or "static"}')
    print(f'wrote {MANIFEST.relative_to(ROOT).as_posix()} for tools/check-font.php')


if __name__ == '__main__':
    main()

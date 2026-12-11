#!/usr/bin/env python3
"""Builds the BC Sans subsets the mukurtu_v4 theme serves.

BC Sans covers Latin with the extended letters, IPA and combining marks that
many Indigenous orthographies use, plus Canadian Aboriginal Syllabics and
Greek. Most pages only need the Latin part, so each face is split in three:

- main: everything except Syllabics and Greek. Combining marks only position
  correctly when they come from the same file as the letter they sit on, so
  every Latin, IPA and combining character stays in this one file.
- syllabics: Canadian Aboriginal Syllabics and its extension.
- greek: Greek and Greek Extended.

The theme's @font-face rules (components/00-base/typography/_fonts.scss)
give the syllabics and greek files a unicode-range, so browsers download them
only for pages that use those characters. The full fonts stay in the repo as
the source for this script and as the .woff fallback.

Usage, from the repository root:

    python3 -m venv /tmp/fonttools
    /tmp/fonttools/bin/pip install fonttools brotli
    /tmp/fonttools/bin/python scripts/fonts/subset-bc-sans.py

Keep SUBSETS in step with the unicode-range values in _fonts.scss.
"""

from pathlib import Path

from fontTools import subset
from fontTools.ttLib import TTFont

FONTS = Path(__file__).resolve().parents[2] / 'themes' / 'mukurtu_v4' / 'fonts'
FACES = ['Regular', 'Italic', 'Bold', 'BoldItalic']

# Code point ranges split out of the main file, by subset name.
SUBSETS = {
    'syllabics': [(0x1400, 0x167F), (0x18B0, 0x18FF)],
    'greek': [(0x0370, 0x03FF), (0x1F00, 0x1FFF)],
}


def split_out(codepoint: int) -> bool:
    """Whether a code point belongs to one of the split-out subsets."""
    return any(low <= codepoint <= high for ranges in SUBSETS.values() for low, high in ranges)


def build(source: Path, codepoints: list[int], output: Path) -> None:
    """Writes a WOFF2 subset of source with the given code points."""
    options = subset.Options()
    options.flavor = 'woff2'
    options.layout_features = ['*']
    options.name_IDs = ['*']
    options.notdef_outline = True
    font = subset.load_font(str(source), options)
    subsetter = subset.Subsetter(options)
    subsetter.populate(unicodes=codepoints)
    subsetter.subset(font)
    subset.save_font(font, str(output), options)


def main() -> None:
    for face in FACES:
        source = FONTS / f'BCSans-{face}.woff2'
        cmap = TTFont(str(source)).getBestCmap()
        build(source, [c for c in cmap if not split_out(c)], FONTS / f'BCSans-{face}-main.woff2')
        for name, ranges in SUBSETS.items():
            codepoints = [c for c in cmap if any(low <= c <= high for low, high in ranges)]
            build(source, codepoints, FONTS / f'BCSans-{face}-{name}.woff2')
        print(f'Built BC Sans {face} subsets.')


if __name__ == '__main__':
    main()

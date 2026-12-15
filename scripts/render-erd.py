#!/usr/bin/env python3
"""Extract Mermaid diagrams and render PNG/SVG with Mermaid CLI (mmdc)."""

import argparse
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import re
import shutil
import subprocess


ROOT = Path(__file__).resolve().parents[1]
DOCS = ROOT / 'docs' / 'erd'
DIAGRAMS = {
    'README': ['overview'],
    'mongodb': ['mongodb-catalog', 'mongodb-learning', 'mongodb-supervision',
                'mongodb-admin', 'mongodb-support'],
    'redis': ['redis'],
    'neo4j': ['neo4j'],
    'elasticsearch': ['elasticsearch'],
}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--mmdc', default='mmdc', help='Path to Mermaid CLI')
    parser.add_argument('--puppeteer-config', help='Optional browser configuration JSON')
    args = parser.parse_args()
    if shutil.which(args.mmdc) is None:
        parser.error('Mermaid CLI not found; install mmdc or supply --mmdc /path/to/mmdc')
    sources = DOCS / 'mermaid'
    images = DOCS / 'images'
    required = [DOCS / f'{name}.md' for name in DIAGRAMS]
    required.append(sources / 'config.json')
    if args.puppeteer_config:
        required.append(Path(args.puppeteer_config))
    for path in required:
        if not path.is_file():
            parser.error(f'Missing input: {path}. ERD documents must be supplied locally.')

    diagrams = []
    for document, names in DIAGRAMS.items():
        blocks = re.findall(r'```mermaid\n(.*?)```',
                            (DOCS / f'{document}.md').read_text(encoding='utf-8'), re.S)
        if len(blocks) != len(names):
            parser.error(f'Diagram count changed in {document}.md; update DIAGRAMS')
        diagrams.extend(zip(names, blocks))

    images.mkdir(exist_ok=True)
    tasks = []
    for name, block in diagrams:
        source = sources / f'{name}.mmd'
        source.write_text(block, encoding='utf-8')
        tasks.extend((source, images / f'{name}.{ext}') for ext in ('png', 'svg'))

    def render(task):
        source, destination = task
        command = [args.mmdc, '-i', str(source), '-o', str(destination),
                   '-c', str(sources / 'config.json'), '-b', 'white',
                   '--size', '3200', '-s', '2']
        if args.puppeteer_config:
            command.extend(['-p', args.puppeteer_config])
        subprocess.run(command, check=True)
        print(destination.relative_to(ROOT), flush=True)

    with ThreadPoolExecutor(max_workers=2) as pool:
        list(pool.map(render, tasks))


if __name__ == '__main__':
    main()

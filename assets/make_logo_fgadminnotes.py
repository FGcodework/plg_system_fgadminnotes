#!/usr/bin/env python3
"""Generate assets/logo.svg + logo.png + logo.webp (FG series clay-style app icon).

Usage:  python make_logo_fgadminnotes.py
Needs:  playwright (chromium) and Pillow.  Output: 512x512, transparent corners.
"""
import io, pathlib

SVG = """<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512" width="512" height="512">
  <defs>
    <linearGradient id="bg" x1="0" y1="0" x2="0" y2="1">
      <stop offset="0" stop-color="#0c2140"/><stop offset="1" stop-color="#103459"/>
    </linearGradient>
    <linearGradient id="clay" x1="0" y1="0" x2="0" y2="1">
      <stop offset="0" stop-color="#f6f4ef"/><stop offset="1" stop-color="#d6d3cb"/>
    </linearGradient>
    <linearGradient id="clay2" x1="0" y1="0" x2="0" y2="1">
      <stop offset="0" stop-color="#e4e1d9"/><stop offset="1" stop-color="#c2beb4"/>
    </linearGradient>
    <linearGradient id="coral" x1="0" y1="0" x2="0" y2="1">
      <stop offset="0" stop-color="#f26b4d"/><stop offset="1" stop-color="#d84a2b"/>
    </linearGradient>
    <linearGradient id="steel" x1="0" y1="0" x2="1" y2="1">
      <stop offset="0" stop-color="#f1f1ee"/><stop offset="1" stop-color="#b9bcc2"/>
    </linearGradient>
    <filter id="sh" x="-20%" y="-20%" width="140%" height="150%">
      <feDropShadow dx="0" dy="10" stdDeviation="9" flood-color="#000" flood-opacity="0.38"/>
    </filter>
    <filter id="grain" x="0" y="0" width="100%" height="100%">
      <feTurbulence type="fractalNoise" baseFrequency="1.6" numOctaves="2" seed="7" result="n"/>
      <feColorMatrix in="n" type="matrix" values="0 0 0 0 0.35  0 0 0 0 0.33  0 0 0 0 0.30  0 0 0 1.1 -0.45" result="s"/>
      <feComposite in="s" in2="SourceGraphic" operator="in"/>
    </filter>
    <clipPath id="cf"><rect x="140" y="146" width="212" height="236" rx="30"/></clipPath>
    <clipPath id="cb"><rect x="140" y="112" width="212" height="40" rx="30"/></clipPath>
  </defs>

  <rect width="512" height="512" rx="112" fill="url(#bg)"/>

  <!-- stack of notes (like the FG Adminer disks) -->
  <g filter="url(#sh)">
    <rect x="152" y="104" width="188" height="150" rx="28" fill="url(#clay2)"/>
    <rect x="146" y="124" width="200" height="160" rx="28" fill="url(#clay2)"/>
    <rect x="140" y="146" width="212" height="236" rx="30" fill="url(#clay)"/>
  </g>
  <!-- layer edges -->
  <path d="M140 176 Q246 192 352 176" fill="none" stroke="#fff" stroke-opacity=".75" stroke-width="3"/>
  <!-- grain -->
  <g clip-path="url(#cf)"><rect x="140" y="146" width="212" height="236" filter="url(#grain)" opacity=".55"/></g>

  <!-- coral bullets + clay ridge lines -->
  <g>
    <circle cx="178" cy="228" r="9" fill="url(#coral)"/>
    <circle cx="178" cy="282" r="9" fill="url(#coral)"/>
    <circle cx="178" cy="336" r="9" fill="url(#coral)"/>
    <g stroke-linecap="round" stroke-width="13" stroke="#c9c4b8">
      <line x1="204" y1="228" x2="320" y2="228"/>
      <line x1="204" y1="282" x2="308" y2="282"/>
      <line x1="204" y1="336" x2="270" y2="336"/>
    </g>
    <g stroke-linecap="round" stroke-width="3" stroke="#fff" stroke-opacity=".8">
      <line x1="206" y1="223" x2="316" y2="223"/>
      <line x1="206" y1="277" x2="304" y2="277"/>
      <line x1="206" y1="331" x2="266" y2="331"/>
    </g>
  </g>

  <!-- coral padlock -->
  <g transform="translate(338 292)" filter="url(#sh)">
    <path d="M18 48 V32 a28 28 0 0 1 56 0 V48" fill="none" stroke="url(#steel)" stroke-width="13" stroke-linecap="round"/>
    <rect x="0" y="44" width="92" height="74" rx="18" fill="url(#coral)"/>
    <rect x="3" y="47" width="86" height="68" rx="15" fill="none" stroke="#fff" stroke-opacity=".28" stroke-width="3"/>
    <circle cx="46" cy="72" r="8.5" fill="#2a0f08" fill-opacity=".85"/>
    <rect x="42" y="75" width="8" height="22" rx="4" fill="#2a0f08" fill-opacity=".85"/>
  </g>
</svg>
"""

def main():
    here = pathlib.Path(__file__).resolve().parent
    (here / "logo.svg").write_text(SVG, encoding="utf-8")
    from playwright.sync_api import sync_playwright
    from PIL import Image
    with sync_playwright() as p:
        b = p.chromium.launch()
        pg = b.new_page(viewport={"width": 512, "height": 512})
        pg.set_content('<html><body style="margin:0;background:transparent">%s</body></html>' % SVG)
        png = pg.screenshot(omit_background=True, clip={"x": 0, "y": 0, "width": 512, "height": 512})
        b.close()
    (here / "logo.png").write_bytes(png)
    Image.open(io.BytesIO(png)).convert("RGBA").save(here / "logo.webp", "WEBP", quality=92, method=6)
    print("written: logo.svg, logo.png, logo.webp")

if __name__ == "__main__":
    main()

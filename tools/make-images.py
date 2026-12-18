#!/usr/bin/env python3
"""Build the player images from the generated ship pictures in images/.

images/mvcaroline.png       North      (MV Caroline)
images/ross-on-mooring.png  Main       (MV Ross Revenge), also the faded background
images/flashback.png        Flashback  (Mi Amigo)

Banners: the same banner crop as the ship pictures' banner previews
(1280x720 cropped to rows 8..700, resized to 644x348), saved as JPEG and WebP.
Background: the Main picture, same crop, faded towards the page's paper colour.
The pictures' metadata (XMP and EXIF: "Image created by Webby (Grok Bot)",
AI-generated) is copied into every output file.
Run from the repo root: python3 tools/make-images.py
"""
from PIL import Image

SRC = "images/"
OUT = "public/player/assets/img/"
PAPER = (235, 229, 213)  # #ebe5d5
BANNER = (644, 348)


def banner(name):
    im = Image.open(SRC + name + ".png")
    meta = {}
    xmp = im.info.get("xmp") or im.info.get("XML:com.adobe.xmp")
    if isinstance(xmp, str):
        xmp = xmp.encode("utf-8")
    if xmp:
        meta["xmp"] = xmp
    if im.info.get("exif"):
        meta["exif"] = im.info["exif"]
    w, h = im.size
    bh = round(w * BANNER[1] / BANNER[0])
    y0 = 8 if (w, h) == (1280, 720) else (h - bh) // 2
    im = im.convert("RGB").crop((0, y0, w, y0 + bh)).resize(BANNER, Image.LANCZOS)
    return im, meta


for name in ("mvcaroline", "ross-on-mooring", "flashback"):
    im, meta = banner(name)
    im.save(OUT + name + ".jpg", quality=82, optimize=True, progressive=True, **meta)
    im.save(OUT + name + ".webp", quality=78, method=6, **meta)

bg, meta = banner("ross-on-mooring")
paper = Image.new("RGB", bg.size, PAPER)
faded = Image.blend(paper, bg, 0.14)
faded.save(OUT + "bg-faded.jpg", quality=70, optimize=True, progressive=True, **meta)
faded.save(OUT + "bg-faded.webp", quality=60, method=6, **meta)

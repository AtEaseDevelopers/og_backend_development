"""
A PDF's first page as a picture (user, 24 Dec 2026): what the check screen of Upload Delivery Order shows when the
document is read by Google Vision and the server has no pdftoppm / Ghostscript.

    python pdf_page.py <input.pdf> <output.jpg>

Needs:  pip install pymupdf   (already there where PaddleOCR is set up)
"""
import sys

import pymupdf

MAX_SIDE = 3600

page = pymupdf.open(sys.argv[1])[0]
zoom = min(300 / 72, MAX_SIDE / max(page.rect.width, page.rect.height))
page.get_pixmap(matrix=pymupdf.Matrix(zoom, zoom), alpha=False).save(sys.argv[2], jpg_quality=88)

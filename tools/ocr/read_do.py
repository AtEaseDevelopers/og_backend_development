"""
Reads a customer's Delivery Order with PaddleOCR (user, 2 Dec 2026): a scanned PDF or a photo.

    python read_do.py <input file> <output prefix>

Writes <prefix>.jpg (the page as a picture: a PDF's first page, or the photo) and <prefix>.json:

    {"width": 1654, "height": 2339, "image": "<prefix>.jpg",
     "lines": [{"text": "ACME INDUSTRIES SDN BHD", "score": 0.998, "box": [0.32, 0.06, 0.78, 0.09]}, ...]}

box = left, top, right, bottom as fractions of the page. On a failure the JSON is {"error": "..."}.
Which line is the customer, the consignee or the DO number is decided by the system (DeliveryOrderLayout), not here.

Needs (Python 3.9 - 3.13):  pip install paddlepaddle==3.3.1 paddleocr==3.7.0 pymupdf
The first run downloads the models (about 150 MB). About a minute and 2 GB of memory a page on a CPU server.
"""
import json
import os
import sys

MAX_SIDE = 2400  # a larger photo is made smaller: not read better, only slower


def write(prefix, data):
    tmp = prefix + '.json.tmp'
    with open(tmp, 'w', encoding='utf-8') as handle:
        json.dump(data, handle, ensure_ascii=False)
    os.replace(tmp, prefix + '.json')  # the system sees the result only when it is whole


def page_image(source, prefix):
    import cv2
    import numpy

    target = prefix + '.jpg'

    with open(source, 'rb') as handle:
        head = handle.read(5)

    if head.startswith(b'%PDF'):
        import pymupdf

        page = pymupdf.open(source)[0]
        zoom = min(200 / 72, MAX_SIDE / max(page.rect.width, page.rect.height))
        pix = page.get_pixmap(matrix=pymupdf.Matrix(zoom, zoom), alpha=False)
        image = numpy.frombuffer(pix.samples, dtype=numpy.uint8).reshape(pix.height, pix.width, 3)[:, :, ::-1]
    else:
        image = cv2.imdecode(numpy.fromfile(source, dtype=numpy.uint8), cv2.IMREAD_COLOR)

        if image is None:
            raise ValueError('The file is not a picture that can be read.')

    height, width = image.shape[:2]
    scale = MAX_SIDE / max(height, width)

    if scale < 1:
        image = cv2.resize(image, (int(width * scale), int(height * scale)), interpolation=cv2.INTER_AREA)
    elif max(height, width) < 900:
        # a small piece cut out of the page (the box): made larger, small handwriting is read better
        image = cv2.resize(image, None, fx=2, fy=2, interpolation=cv2.INTER_CUBIC)

    cv2.imwrite(target, image, [cv2.IMWRITE_JPEG_QUALITY, 88])

    return target, image.shape[1], image.shape[0]


def main():
    source, prefix = sys.argv[1], sys.argv[2]

    try:
        target, width, height = page_image(source, prefix)

        from paddleocr import PaddleOCR

        # enable_mkldnn stays False: paddlepaddle 3.3 crashes with it
        ocr = PaddleOCR(lang='en', enable_mkldnn=False, use_doc_orientation_classify=False,
                        use_doc_unwarping=False, use_textline_orientation=False)
        result = ocr.predict(target)[0]
        lines = []

        for text, score, box in zip(result['rec_texts'], result['rec_scores'], result['rec_boxes']):
            text = str(text).strip()

            if text == '':
                continue

            x0, y0, x1, y1 = [float(v) for v in box]
            lines.append({
                'text': text,
                'score': round(float(score), 3),
                'box': [round(x0 / width, 4), round(y0 / height, 4), round(x1 / width, 4), round(y1 / height, 4)],
            })

        write(prefix, {'width': width, 'height': height, 'image': os.path.basename(target), 'lines': lines})
    except Exception as error:  # noqa: BLE001 - whatever went wrong is shown to the user
        write(prefix, {'error': str(error) or error.__class__.__name__})
        sys.exit(1)


if __name__ == '__main__':
    main()

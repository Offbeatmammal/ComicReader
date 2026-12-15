#!/usr/bin/env python3
"""Logo matching for the scanner (src/Scan/Logos.php). Optional: it needs OpenCV
(`apt install python3-opencv`, or `pip install opencv-python-headless`). Without it, the scanner skips this step.

Reads {"refs": [thumbnail path, ...], "pages": [thumbnail path, ...]} as JSON on stdin. Writes one list for each page:
how many SIFT features of each ref show again on that page at one scale and offset, so anywhere on the page.
    python3 bin/logos.py --check     exits 0 when OpenCV is installed
"""
import json, sys

import cv2, numpy

if "--check" in sys.argv:
    sys.exit(0 if hasattr(cv2, "SIFT_create") else 1)
cv2.setNumThreads(1)
sift = cv2.SIFT_create(nfeatures=1500)
matcher = cv2.FlannBasedMatcher(dict(algorithm=1, trees=4), dict(checks=32))  # faster than brute force
cache = {}


def features(path):
    if path not in cache:
        im = cv2.imread(path, cv2.IMREAD_GRAYSCALE)
        kp, des = sift.detectAndCompute(im, None) if im is not None else ((), None)
        cache[path] = (numpy.float32([k.pt for k in kp]), des) if des is not None and len(kp) >= 8 else None
    return cache[path]


def inliers(a, b):
    if a is None or b is None:
        return 0
    m = [x[0] for x in matcher.knnMatch(a[1], b[1], k=2) if len(x) == 2 and x[0].distance < .75 * x[1].distance]
    if len(m) < 6:
        return 0
    M, mask = cv2.estimateAffinePartial2D(a[0][[x.queryIdx for x in m]], b[0][[x.trainIdx for x in m]],
                                          method=cv2.RANSAC, ransacReprojThreshold=4)
    return int(mask.sum()) if M is not None and .5 < float(numpy.hypot(M[0, 0], M[1, 0])) < 2 else 0


job = json.load(sys.stdin)
json.dump([[inliers(features(r), features(p)) for r in job["refs"]] for p in job["pages"]], sys.stdout)

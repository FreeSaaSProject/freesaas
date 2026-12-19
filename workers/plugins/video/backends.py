"""Inference backends: yolo (default) and optional rfdetr_siglip.

RF-DETR + SigLIP2 is opt-in. Missing packages fall back to YOLO with a warning.
Dual-phase collect (staff_only / guests_only) labels person crops by phase for SigLIP train.
"""
from __future__ import annotations

import logging
from typing import Any, Dict, List, Optional, Tuple

log = logging.getLogger("video.backends")

BACKEND_YOLO = "yolo"
BACKEND_RFDETR_SIGLIP = "rfdetr_siglip"


def normalize_backend(name: str) -> str:
    n = (name or "").strip().lower()
    if n in ("rfdetr_siglip", "rf-detr", "rfdetr", "siglip"):
        return BACKEND_RFDETR_SIGLIP
    return BACKEND_YOLO


def infer_image(
    *,
    backend: str,
    weights: str,
    img_bgr_or_path: Any,
    conf: float,
    iou: float,
    classes_meta: Optional[List[dict]] = None,
    classifier_weights: str = "",
) -> Tuple[List[dict], Any]:
    """Return (boxes, annotated_bgr). boxes use class_id/class_name/confidence/xyxy."""
    backend = normalize_backend(backend)
    if backend == BACKEND_RFDETR_SIGLIP:
        try:
            return _infer_rfdetr_siglip(
                weights=weights,
                img=img_bgr_or_path,
                conf=conf,
                classes_meta=classes_meta,
                classifier_weights=classifier_weights,
            )
        except Exception as e:  # noqa: BLE001
            log.warning("rfdetr_siglip failed (%s) — falling back to YOLO", e)
    # Lazy import to avoid cycle with worker.load_yolo
    from worker import run_infer_bytes, load_yolo  # type: ignore
    import cv2
    import numpy as np

    if isinstance(img_bgr_or_path, (str, bytes)):
        # path or handled below
        pass
    if isinstance(img_bgr_or_path, str):
        raw = open(img_bgr_or_path, "rb").read()
        boxes, ann = run_infer_bytes(weights, raw, conf, iou, classes_meta)
        return boxes, ann
    if isinstance(img_bgr_or_path, (bytes, bytearray)):
        boxes, ann = run_infer_bytes(weights, bytes(img_bgr_or_path), conf, iou, classes_meta)
        return boxes, ann
    # ndarray BGR
    ok, buf = cv2.imencode(".jpg", img_bgr_or_path)
    if not ok:
        return [], img_bgr_or_path
    boxes, ann = run_infer_bytes(weights, buf.tobytes(), conf, iou, classes_meta)
    return boxes, ann


def _infer_rfdetr_siglip(
    *,
    weights: str,
    img: Any,
    conf: float,
    classes_meta: Optional[List[dict]],
    classifier_weights: str,
) -> Tuple[List[dict], Any]:
    """Detect people with RF-DETR, classify crops with SigLIP2 when classifier_weights set."""
    import cv2
    import numpy as np

    if isinstance(img, str):
        frame = cv2.imread(img)
    elif isinstance(img, (bytes, bytearray)):
        arr = np.frombuffer(bytes(img), dtype=np.uint8)
        frame = cv2.imdecode(arr, cv2.IMREAD_COLOR)
    else:
        frame = img
    if frame is None:
        return [], frame

    from rfdetr import RFDETRBase  # type: ignore

    # weights may be a size name or checkpoint path; package default if empty
    model = RFDETRBase(pretrain_weights=weights or None) if weights else RFDETRBase()
    detections = model.predict(frame, threshold=conf)
    boxes: List[dict] = []
    # supervision / rfdetr Detections-like
    xyxy = getattr(detections, "xyxy", None)
    if xyxy is None and hasattr(detections, "boxes"):
        xyxy = detections.boxes
    if xyxy is None:
        return [], frame

    class_names = []
    if classes_meta:
        class_names = [str(c.get("name") or c.get("label") or i) for i, c in enumerate(classes_meta)]

    clf = None
    if classifier_weights:
        clf = _load_siglip_classifier(classifier_weights, class_names or ["staff", "guest"])

    import numpy as np

    for i, box in enumerate(np.asarray(xyxy)):
        x1, y1, x2, y2 = [float(v) for v in box[:4]]
        crop = frame[max(0, int(y1)) : int(y2), max(0, int(x1)) : int(x2)]
        cls_id = 0
        cname = class_names[0] if class_names else "person"
        conf_v = float(conf)
        if clf is not None and crop is not None and crop.size > 0:
            cls_id, cname, conf_v = clf(crop)
        boxes.append(
            {
                "class_id": int(cls_id),
                "class_name": cname,
                "confidence": conf_v,
                "conf": conf_v,
                "xyxy": [x1, y1, x2, y2],
            }
        )
        color = (0, 200, 0)
        cv2.rectangle(frame, (int(x1), int(y1)), (int(x2), int(y2)), color, 2)
        cv2.putText(
            frame,
            f"{cname} {conf_v:.2f}",
            (int(x1), max(0, int(y1) - 4)),
            cv2.FONT_HERSHEY_SIMPLEX,
            0.5,
            color,
            1,
        )
    return boxes, frame


def _load_siglip_classifier(weights_path: str, class_names: List[str]):
    """Return callable crop_bgr -> (class_id, name, conf)."""
    import torch
    from PIL import Image
    import cv2
    from transformers import AutoProcessor, AutoModelForImageClassification  # type: ignore

    device = "cuda" if torch.cuda.is_available() else "cpu"
    model = AutoModelForImageClassification.from_pretrained(weights_path).to(device)
    processor = AutoProcessor.from_pretrained(weights_path)
    model.eval()
    id2label = getattr(model.config, "id2label", None) or {
        i: n for i, n in enumerate(class_names)
    }

    def predict(crop_bgr):
        rgb = cv2.cvtColor(crop_bgr, cv2.COLOR_BGR2RGB)
        pil = Image.fromarray(rgb)
        inputs = processor(images=pil, return_tensors="pt").to(device)
        with torch.no_grad():
            logits = model(**inputs).logits
            probs = torch.softmax(logits, dim=-1)[0]
            cid = int(torch.argmax(probs).item())
            conf = float(probs[cid].item())
        name = str(id2label.get(cid, id2label.get(str(cid), class_names[cid] if cid < len(class_names) else cid)))
        return cid, name, conf

    return predict


def phase_label_class_id(phase: str, staff_id: int = 0, guest_id: int = 1) -> int:
    """Map dual-phase collect to class id for auto YOLO labels / SigLIP crops."""
    p = (phase or "").strip().lower()
    if p in ("staff_only", "solo_class", "staff"):
        return int(staff_id)
    if p in ("guests_only", "other_class", "guest", "guests"):
        return int(guest_id)
    return int(staff_id)

"""Split a surveyed wet mask into its primary beach and secondary water.

Use the significant connected body closest to the pin, including the cropped
ocean just off a park entrance. Other disconnected water gets a sheltered
treatment. This distinction is visual. It does not infer depths or tides.
"""
from pathlib import Path

import numpy as np
from PIL import Image
from scipy import ndimage as nd


def _components(ground):
    if isinstance(ground, (str, Path)):
        with Image.open(ground) as image:
            ground = np.asarray(image)
    wet = ground[..., 2] > 127
    parts, count = nd.label(wet)
    if not count:
        return wet, wet
    sizes = np.bincount(parts.ravel())
    large = sizes >= min(3000, sizes[1:].max())
    large[0] = False
    yy, xx = np.nonzero(large[parts])
    h, w = wet.shape
    nearest = np.argmin((xx + .5 - w / 2)**2 + (yy + .5 - h / 2)**2)
    main = parts[yy[nearest], xx[nearest]]
    return wet, parts == main


def coast(ground):
    """Return the main water body as a full-resolution boolean mask."""
    return _components(ground)[1]


def shelter_runs(ground):
    """Half-resolution lagoon runs for the spare alpha of the shadow mask.

    Consecutive pairs are flattened, half-open intervals [start, end).
    Only disconnected water bodies of at least 480 m² receive this treatment.
    """
    wet, main = _components(ground)
    if wet.shape != (576, 768):
        raise ValueError("Expected a 768 by 576 m survey crop")
    secondary, _ = nd.label(wet & ~main)
    keep = np.bincount(secondary.ravel()) >= 480
    keep[0] = False
    cells = keep[secondary].reshape(288, 2, 384, 2).sum(axis=(1, 3)) >= 2
    # Pad only the shading stencil, never the underlying wet mask. Bilinear
    # sampling must not add a thin surf line at the edge of a sheltered pond.
    cells = nd.maximum_filter(cells, size=5) & ~main.reshape(288, 2, 384, 2).any(axis=(1, 3))
    return np.flatnonzero(np.diff(np.r_[False, cells.ravel(), False])).tolist()


def _crash_boat(scene):
    """Provisional surf treatment aligned to the historical beach photograph.

    The 3DEP water edge visibly crosses open shallows and docks. Trace the
    July 2018 FEMA aerial at 0.4 m/px (x east, y south, relative to NW).
    These artist estimates affect only the blue animation mask. They are
    neither a survey nor a replacement for the public beach pin, NOAA coast,
    terrain heights, depth measurements or an access or safety assessment.
    """
    import json
    meta = json.loads((scene / 'scene.json').read_bytes())
    if (meta['crs'] != 6566 or meta['slug'] != 'crash-boat-beach'
            or not np.allclose(meta['bounds'], [122435.69745, 269086.29297,
                                                123203.69745, 269662.29297], atol=.05, rtol=0)
            or not meta['imagery'] or not all(s['date'].startswith('2018-07-11') for s in meta['imagery'])):
        raise ValueError("Recheck the Crash Boat visual mask against this crop and imagery")
    with Image.open(scene / 'ground.png') as image:
        data = np.array(image)
    if data.shape != (576, 768, 3):
        raise ValueError("Expected a 768 by 576 m RGB survey crop")
    # The two ends meet the unmodified coastal mask at rocky outcrops.
    shore = [(629, 350), (662, 384), (697, 412), (736, 437),
             (768, 452), (790, 482), (809, 530), (821, 578),
             (843, 632), (857, 693), (871, 753), (886, 811),
             (906, 858), (923, 887), (946, 902), (990, 921),
             (1032, 940), (1065, 964), (1095, 995), (1124, 1027),
             (1152, 1062), (1178, 1103), (1198, 1150)]
    # Exclude the pier deck and its fingers. Widths are in aerial pixels.
    docks = [(781,1051,860,973,5), (860,973,960,885,15),
             (868,967,891,1042,14), (891,1042,856,1091,14),
             (896,944,920,1018,9), (921,921,946,996,9),
             (946,903,971,973,9), (969,883,978,923,7)]
    yy, xx = (np.indices(data.shape[:2]) + .5) * 2.5
    sx, sy = np.transpose(shore)
    edge = np.interp(yy, sy, sx)
    mask = xx <= edge
    for x0, y0, x1, y1, width in docks:
        dx, dy = x1-x0, y1-y0
        t = np.clip(((xx-x0)*dx + (yy-y0)*dy)/(dx*dx + dy*dy), 0, 1)
        mask &= (xx-x0-dx*t)**2 + (yy-y0-dy*t)**2 > (.5*width)**2
    patch = nd.gaussian_filter(mask.astype('float32'), .72)
    # Keep all original bytes outside this pilot's inspected beach section.
    region = (yy >= sy[0]) & (yy <= sy[-1]) & (xx > 560) & (xx < 1230)
    data[..., 2][region] = np.rint(patch[region] * 255).astype('uint8')
    return data


def refine(scenes, out):
    """Write a derived render texture separately from the input scenes."""
    slug = 'crash-boat-beach'
    target = out / slug / 'ground.png'
    if target.resolve() == (scenes / slug / 'ground.png').resolve():
        raise ValueError("Choose a separate output folder to preserve the source")
    data = _crash_boat(scenes / slug)
    target.parent.mkdir(exist_ok=True, parents=True)
    Image.fromarray(data).save(target, compress_level=4)
    return target


if __name__ == '__main__':
    import argparse
    parser = argparse.ArgumentParser(description=refine.__doc__)
    parser.add_argument('--scenes', type=Path, required=True)
    parser.add_argument('--out', type=Path, required=True)
    args = parser.parse_args()
    print(refine(args.scenes, args.out))

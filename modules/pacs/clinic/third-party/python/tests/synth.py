"""Синтетичні DICOM-набори для тестів."""
from __future__ import annotations

import numpy as np
from pydicom.dataset import Dataset, FileMetaDataset
from pydicom.uid import ExplicitVRLittleEndian, ImplicitVRLittleEndian, generate_uid

STUDY = "1.2.826.0.1.3680043.9.7777.1"
CT = "1.2.840.10008.5.1.4.1.1.2"
SR = "1.2.840.10008.5.1.4.1.1.88.11"


def make(i: int, kind: str, study: str = STUDY, series: str = "1.2.3.4.5"):
    rng = np.random.default_rng(i + 1)
    yy, xx = np.mgrid[0:128, 0:128]
    implicit = (i % 2 == 0)
    fm = FileMetaDataset()
    fm.TransferSyntaxUID = ImplicitVRLittleEndian if implicit else ExplicitVRLittleEndian
    ds = Dataset()
    ds.file_meta = fm
    ds.SOPClassUID = CT if kind != "sr" else SR
    ds.SOPInstanceUID = generate_uid()
    ds.StudyInstanceUID = study
    ds.SeriesInstanceUID = series
    ds.PatientID = "123456"
    ds.PatientName = "Test^Patient"
    ds.StudyDescription = "CT test"
    ds.StudyDate = "20261105"
    ds.Modality = "CT" if kind != "sr" else "SR"
    ds.InstanceNumber = i + 1
    fm.MediaStorageSOPClassUID = ds.SOPClassUID
    fm.MediaStorageSOPInstanceUID = ds.SOPInstanceUID
    ds.is_little_endian = True
    ds.is_implicit_VR = implicit
    if kind == "sr":
        return ds
    if kind == "ct":
        img = (1000 + 800 * np.sin(xx / (10 + i)) * np.cos(yy / 23.0) + rng.normal(0, 6, (128, 128))).clip(0, 4095)
    elif kind == "noise":
        img = rng.integers(0, 4096, (32, 32))
    elif kind == "mono1":
        img = (200 + 100 * np.sin(xx / 9.0)).clip(0, 4095)
    ds.Rows, ds.Columns = img.shape
    ds.SamplesPerPixel = 1
    ds.PhotometricInterpretation = "MONOCHROME1" if kind == "mono1" else "MONOCHROME2"
    ds.BitsAllocated, ds.BitsStored, ds.HighBit, ds.PixelRepresentation = 16, 12, 11, 0
    ds.PixelSpacing = [0.7, 0.7]
    ds.SliceThickness = 2.5
    ds.WindowCenter, ds.WindowWidth = 1000, 1600
    ds.PixelData = img.astype("<u2").tobytes()
    return ds


def study(n_ct: int = 6):
    """n_ct КТ-знімків, один 'noise' (не стискається вигідно), один SR."""
    return [make(i, "ct") for i in range(n_ct)] + [make(n_ct, "noise"), make(n_ct + 1, "sr")]


def save_all(datasets, folder: str) -> list[str]:
    import os

    os.makedirs(folder, exist_ok=True)
    paths = []
    for ds in datasets:
        p = os.path.join(folder, str(ds.SOPInstanceUID))
        ds.save_as(p, enforce_file_format=True)
        paths.append(p)
    return paths

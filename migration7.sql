USE visura;

-- Kecerahan & kontras otomatis, serta metadata waktu/lokasi (EXIF foto, tag video)
ALTER TABLE media
  ADD taken_at DATETIME NULL,
  ADD gps_lat DECIMAL(9,6) NULL,
  ADD gps_lng DECIMAL(9,6) NULL,
  ADD enhanced TINYINT(1) NOT NULL DEFAULT 0,
  ADD brightness_before DECIMAL(5,1) NULL,
  ADD brightness_after DECIMAL(5,1) NULL,
  ADD enh_contrast_before DECIMAL(5,1) NULL,
  ADD enh_contrast_after DECIMAL(5,1) NULL,
  ADD enh_gamma DECIMAL(4,2) NULL;

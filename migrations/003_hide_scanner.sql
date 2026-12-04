-- A scanner page someone has confirmed (a scan group's credit page) is hidden from reading, as the editor and
-- the importer now do for new ones (Editor::setKind, Importer::importPages)
UPDATE page SET hidden = 1 WHERE kind = 'scanner' AND source = 'manual';

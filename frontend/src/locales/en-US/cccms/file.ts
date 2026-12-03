/**
 * Attachment management page.
 *
 * The key set mirrors `zh-CN/file.ts` exactly.
 * File names, category names and similar are user-entered data and are not kept here.
 */
export default {
  /* ---- Left category tree ---- */
  categoryTreeTitle: 'Attachment categories',
  addTopCategory: 'Add top-level category',
  addSubCategory: 'Add subcategory',
  renameCategory: 'Rename / reorder',
  all: 'All',
  uncategorized: 'Uncategorized',
  topCategory: 'Top-level category',

  /* ---- Search / table ---- */
  nameLabel: 'File name',
  /* Prefix match on the server (`LIKE 'x%'` is the only form that can use the index) */
  searchPlaceholder: 'Match from the start',
  extLabel: 'Extension',
  extPlaceholder: 'e.g. png (exact)',
  categoryColumnLabel: 'Category',
  typeLabel: 'Type',
  sizeLabel: 'Size',
  uploadTimeLabel: 'Uploaded at',
  preview: 'Preview',
  view: 'View',
  download: 'Download',
  copyLink: 'Copy link',
  publicLabel: 'Public',
  publicTip: 'Public: direct link for anyone; private: sign-in required',

  /* ---- Toolbar ---- */
  recycleLabel: 'Attachment',
  upload: 'Upload attachment',
  move: 'Move to category',
  moveWithCount: 'Move to category ({count})',
  onlyView: 'Viewing: {name}',
  toolbarTip: 'Over 10MB uploads in chunks; identical files de-duplicated',
  viewTable: 'Table',
  viewGrid: 'Thumbnails',
  deleteConfirm: 'Delete this attachment?',

  /* ---- Category form ---- */
  createCategoryTitle: 'Add category',
  editCategoryTitle: 'Edit category',
  parentCategoryLabel: 'Parent category',
  categoryNameLabel: 'Category name',
  categoryNamePlaceholder: 'e.g. Contract attachments',
  sortLabel: 'Sort',
  remarkLabel: 'Remark',
  remarkPlaceholder: 'Please enter a remark',
  categoryNameRequired: 'Please enter a category name',
  deleteCategoryTitle: 'Delete category',
  deleteCategoryConfirm: 'Delete category "{name}"?',

  /* ---- Move to category ---- */
  moveTitle: 'Move to category',
  targetCategoryLabel: 'Target category',

  /* ---- PDF preview ---- */
  pdfPreview: 'PDF preview',
  openInNewWindow: 'Open in new window',
  close: 'Close',

  /* ---- Messages ---- */
  saveSuccess: 'Saved successfully',
  deleteSuccess: 'Deleted successfully',
  uploadTooLarge: 'A single file cannot exceed 10MB',
  uploadSuccess: 'Uploaded successfully',
  uploadFailed: 'Upload failed',
  uploadTip: 'Pick files, then click "Start upload"',
  uploadChunkNoPermission: 'No chunked upload permission; grant that node first',
  uploadingTip: 'Uploads still running; please wait',
  moveSuccess: 'Moved {count} attachment(s)',
  publicUpdated: 'Visibility updated',
  copyFailed: 'Copy failed, please select and copy the link manually',
  copyPrivateTip: 'Private files have no shareable link; set it public',
  privatePreviewFailed: 'Read failed; please refresh and retry',
}

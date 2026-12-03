/**
 * Dictionary management page (categories / types / data).
 *
 * The key set mirrors `zh-CN/dict.ts` exactly.
 * Category names, dictionary names, item labels and values are user-entered data and are not kept here.
 */
export default {
  /* ---- Category tree ---- */
  categoryTreeTitle: 'Dictionary categories',
  addTopCategory: 'Add top-level category',
  addSubCategory: 'Add subcategory',
  renameCategory: 'Rename / reorder',
  all: 'All',
  uncategorized: 'Uncategorized',
  topCategory: 'Top-level category',

  /* ---- Dictionary types ---- */
  name: 'Dictionary name',
  typeName: 'Dictionary type',
  category: 'Category',
  remark: 'Remark',
  data: 'Dictionary data',
  inputPlaceholder: 'Please enter',
  createType: 'Add dictionary type',
  editType: 'Edit dictionary type',
  namePlaceholder: 'e.g. User gender',
  typePlaceholder: 'e.g. user_gender',
  remarkPlaceholder: 'Please enter a remark',
  nameRequired: 'Please enter a dictionary name',
  typeRequired: 'Please enter a dictionary type',
  typeDeleteConfirm: 'The type and its data are deleted. Continue?',

  /* ---- Category form ---- */
  createCategory: 'Add category',
  editCategory: 'Edit category',
  parentCategory: 'Parent category',
  categoryName: 'Category name',
  categoryNamePlaceholder: 'e.g. System dictionaries',
  categoryNameRequired: 'Please enter a category name',
  deleteCategoryTitle: 'Delete category',
  categoryDeleteConfirm: 'Delete category "{name}"?',

  /* ---- Batch actions ---- */
  batchAction: 'Batch actions',
  batchActionCount: 'Batch actions ({count})',
  batchEnable: 'Batch enable',
  batchDisable: 'Batch disable',
  batchDelete: 'Batch delete',
  batchEnableDone: 'Enabled {count} item(s)',
  batchEnableSkipped: '{affected} enabled, {skipped} skipped',
  batchDisableDone: 'Disabled {count} item(s)',
  batchDisableSkipped: '{affected} disabled, {skipped} skipped',
  batchDeleteDone: 'Deleted {count} item(s)',
  batchDeleteSkipped: '{affected} deleted, {skipped} skipped',
  batchTypeDeleteConfirm: 'Delete {count} type(s) and their data?',
  batchDataDeleteConfirm: 'Delete {count} dictionary item(s)?',

  /* ---- Dictionary data ---- */
  dataTitle: 'Dictionary data - {name}',
  createData: 'Add data',
  editData: 'Edit data',
  label: 'Display name',
  value: 'Value',
  sort: 'Sort',
  status: 'Status',
  enable: 'Enabled',
  disable: 'Disabled',
  labelRequired: 'Please enter a display name',
  valueRequired: 'Please enter a value',
  dataDeleteConfirm: 'Delete this item?',
  onlyView: 'Viewing: {name}',

  /* ---- Common messages ---- */
  saveSuccess: 'Saved successfully',
  deleteSuccess: 'Deleted successfully',
}

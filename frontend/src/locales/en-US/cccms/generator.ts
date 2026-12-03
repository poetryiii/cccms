/**
 * Code generator page.
 *
 * The key set mirrors `zh-CN/generator.ts` exactly (`npm run i18n:check` verifies this).
 * Table names / comments come from user data or the database and are not part of the language pack.
 */
export default {
  /* ---- Not available (rendered inline, no toast) ---- */
  disabledEnvTitle: 'Local development only',
  disabledEnvDesc: '{reason}. Writing files would corrupt production code',
  disabledSwitchTitle: 'Code generator is turned off',
  disabledSwitchDesc: '{reason}. Set CCCMS_GENERATOR_ENABLE=true in server/.env and restart',
  alertTitle: 'Writes files to disk and registers a menu',
  alertDesc: 'Existing files are kept unless overwrite is ticked; then run {cmd}',
  configTitle: 'Generator settings',
  tableLabel: 'Table',
  tablePlaceholder: 'Please select a table',
  tableRequired: 'Please select a table',
  pluginLabel: 'Plugin',
  pluginPlaceholder: 'e.g. cccms or a business plugin name',
  pluginRequired: 'Please enter the plugin name',
  moduleLabel: 'Module',
  modulePlaceholder: 'Leave empty to derive from the table name',
  titleLabel: 'Module title',
  titlePlaceholder: 'e.g. Product',
  titleRequired: 'Please enter the module title',
  overwriteLabel: 'Overwrite',
  overwriteText: 'Allow overwriting existing files',
  preview: 'Preview',
  generate: 'Generate code',
  fieldsTitle: 'Fields ({count})',
  colName: 'Field',
  colType: 'Type',
  colComment: 'Comment',
  colPrimary: 'Primary key',
  yes: 'Yes',
  previewTitle: 'Preview ({count} file(s))',
  resultTitle: 'Result',
  resultMenu: 'Registered menu: {path} (slug: {slug})',
  resultSnippet: 'Paste into {file} to include it:',
  generateSuccess: 'Generated; now run cccms:refresh --scope=perm',
}

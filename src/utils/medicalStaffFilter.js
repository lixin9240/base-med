/**
 * 医护身份展示文案。
 * 约定与后端一致：1=医护；0=非医护（含未采集 null）。
 */

/** @param {unknown} value */
export function medicalStaffLabel(value) {
  if (value === null || value === undefined || value === '') return '未采集'
  return Number(value) === 1 ? '医护人员' : '非医护人员'
}

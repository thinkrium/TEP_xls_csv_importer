# Thinkrium Importer

This Drupal 11 module imports CSV and XLSX files into content and generates table and chart Views. It reads saved Excel formula results without running Excel formulas.

## XLSX quote workbook fix

- Formula cells marked as text with an empty or omitted stored value import as blank. This supports workbooks that use formulas to leave an output blank when a required input is missing.
- Other formula cells without saved results still fail with the cell address in the Drupal log. Recalculate and save the file in a spreadsheet application before uploading it again.
- Excel-style numeric values, including scientific notation and values with more than six decimal places, can import as decimals. Values are rounded to Drupal's existing six-decimal storage precision; values that cannot fit the field are not coerced.
- The archive, upload, and XML safety checks and the existing Views and Charts generation remain in place. This update does not change existing content or Views.

Replace the existing `thinkrium_importer` module folder, clear Drupal's cache, then use a fresh import form to analyze the same workbook. Map `Quote ID` as text, `Quote Date` as a date, and `Margin Pct` as a decimal. Percentage cells provide the underlying fraction (12% is 0.12).

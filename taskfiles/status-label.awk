# Turns '<id><TAB><status>' lines from a hosting provider into
# '<id><TAB><icon> <status>' for display.
BEGIN {
  OFS = "\t"
  icon["running"] = "🟢"
  icon["paused"] = "⏸️"
  icon["building"] = "🟡"
  icon["deleting"] = "🔴"
}
{ print $1, ($2 in icon ? icon[$2] " " : "") $2 }

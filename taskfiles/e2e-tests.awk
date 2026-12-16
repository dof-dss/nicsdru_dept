# Converts playwright/tests.yml into gum choose options of the form
# "label::tag1 tag2", where the label shows only the group and test set name,
# laid out as a tree. Group rows select every test set in the group:
#
#   content
#     ├ application
#     └ article
#   roles
#     └ author
#
# Expected structure:
#   group:
#     name:
#       - tag

function flush() {
  if (name != "" && tags != "") {
    n++
    groups[n] = group
    names[n] = name
    values[n] = tags
  }
  name = ""; tags = ""
}

{
  sub(/\r$/, "")
  sub(/[ \t]+#.*$/, "")
}

/^[ \t]*(#|$)/ { next }

# Top-level group, e.g. "content:".
/^[^ \t-][^:]*:[ \t]*$/ {
  flush()
  group = $0
  sub(/:.*$/, "", group)
  next
}

# Named test set, e.g. "  application:".
/^[ \t]+[^ \t-][^:]*:[ \t]*$/ {
  flush()
  name = $0
  sub(/^[ \t]+/, "", name)
  sub(/:.*$/, "", name)
  next
}

# Tag, e.g. "    - revisions".
/^[ \t]+-[ \t]*/ {
  tag = $0
  sub(/^[ \t]+-[ \t]*/, "", tag)
  gsub(/["']/, "", tag)
  sub(/^@/, "", tag)
  if (tag != "") tags = (tags == "" ? tag : tags " " tag)
}

END {
  flush()
  for (i = 1; i <= n; i++) {
    # Group row: selecting it runs every test set in the group.
    if (i == 1 || groups[i] != groups[i - 1]) {
      all = ""
      for (j = i; j <= n && groups[j] == groups[i]; j++) all = all " " values[j]
      sub(/^ /, "", all)
      printf "%s::%s\n", groups[i], all
    }
    last = (i == n || groups[i] != groups[i + 1])
    printf "  %s %s::%s\n", (last ? "└" : "├"), names[i], values[i]
  }
}

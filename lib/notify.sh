# Offprint: telling the owner that something has arrived in a site's pigeonhole. Sourced by bin/collect after
# lib/site.sh (for offprint_inside_site); it only defines functions and sets the list below. Works on macOS /bin/bash
# 3.2 and Linux bash.
#
# Said at the fetch, where nothing is opened: so all there is to say is how many comments and how many form
# submissions wait (told apart by their size alone), and for which site. That is all a channel is ever handed: the
# site's name as site.json has it and the two counts, each matched by its pattern before any channel runs (the owner's
# decision, 26 November 2026: never a word of a comment, a name or an address). A channel gets nothing else, so it can
# say nothing else, whatever it is.
#
# The channels are a list fixed here, not read from site.json or the environment (set when this file is sourced, so an
# inherited variable of the same name chooses nothing). Each NAME in it is the function _offprint_notify_NAME of this
# file, run as _offprint_notify_NAME SITE_NAME COMMENTS FORMS, in a shell of its own with nothing to read and its output
# dropped: a channel that fails, or exits, is silent, and never changes its caller's status. A second channel (an email,
# say) is an addition here: a function, and its name in the list; it can carry no more than this one does.
#   macos   one notification, shown by the system's osascript (OFFPRINT_OSASCRIPT instead of /usr/bin/osascript: the
#           tests' seam; never one in the site folder)

unset OFFPRINT_NOTIFY_CHANNELS
OFFPRINT_NOTIFY_CHANNELS="macos"

# offprint_notify_waiting SITE_NAME COMMENTS FORMS: each channel of the list told that COMMENTS comments and FORMS form
# submissions wait. Nothing runs when either count is not one, the name is not a site's, or neither count is above 0
# (there is nothing to say). Always returns 0.
offprint_notify_waiting() {
  local site="${1:-}" comments="${2:-}" forms="${3:-}" channel
  local count='^(0|[1-9][0-9]{0,5})$'
  [[ "$site" =~ ^[a-z][a-z0-9-]{0,30}$ ]] && [[ "$comments" =~ $count ]] && [[ "$forms" =~ $count ]] || return 0
  [ "$comments" != 0 ] || [ "$forms" != 0 ] || return 0
  for channel in $OFFPRINT_NOTIFY_CHANNELS; do
    # only a function of this file's: a name is never looked up on the PATH
    [[ "$channel" =~ ^[a-z][a-z0-9]{0,20}$ ]] && declare -F "_offprint_notify_$channel" > /dev/null || continue
    ( "_offprint_notify_$channel" "$site" "$comments" "$forms" ) > /dev/null 2>&1 < /dev/null || true
  done
  return 0
}

# _offprint_notify_words COMMENTS FORMS: what waits, in the tool's own words: "2 comments are", "1 form submission is",
# "1 comment and 1 form submission are" (then " waiting to be checked", by the channel). For any channel to use.
_offprint_notify_words() {
  local words=""
  case "$1" in 0) ;; 1) words="1 comment" ;; *) words="$1 comments" ;; esac
  case "$2" in 0) ;; 1) words="${words:+$words and }1 form submission" ;; *) words="${words:+$words and }$2 form submissions" ;; esac
  case "$1 $2" in "1 0"|"0 1") printf '%s is' "$words" ;; *) printf '%s are' "$words" ;; esac
}

# _offprint_notify_macos SITE_NAME COMMENTS FORMS: one notification, a count of each kind and the site's name, in the one
# line handed to osascript; none of the three can be more than it looks (offprint_notify_waiting matched them).
_offprint_notify_macos() {
  local osa="${OFFPRINT_OSASCRIPT:-/usr/bin/osascript}"
  [ -f "$osa" ] && [ -x "$osa" ] && ! offprint_inside_site "$osa" || return 0
  "$osa" -e "display notification \"$(_offprint_notify_words "$2" "$3") waiting to be checked\" with title \"Offprint: $1\""
}

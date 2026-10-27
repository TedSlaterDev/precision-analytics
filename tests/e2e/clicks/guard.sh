# Sourced by setup.sh and teardown.sh. teardown.sh ends in `rm -rf`, so the
# scratch path must be a dedicated directory directly BELOW a Claude
# scratchpad: never the scratchpad itself, never anything with "..", and the
# same after symlinks are resolved.

pa_e2e_guard() {
	local e="${1%/}"
	case "$e" in
		*..*) echo "refusing: '..' in $e" >&2; return 1 ;;
	esac
	case "$e" in
		/private/tmp/*/scratchpad/?*|/tmp/*/scratchpad/?*) ;;
		*) echo "refusing: $e is not a directory below a scratchpad" >&2; return 1 ;;
	esac
	local rest="${e##*/scratchpad/}"
	case "$rest" in
		''|*/*) echo "refusing: $e must be a direct child of the scratchpad" >&2; return 1 ;;
	esac
	if [ -d "$e" ]; then
		local real
		real="$(cd "$e" && pwd -P)" || return 1
		case "$real" in
			/private/tmp/*/scratchpad/?*) ;;
			*) echo "refusing: $e resolves to $real" >&2; return 1 ;;
		esac
		case "${real##*/scratchpad/}" in
			''|*/*) echo "refusing: $e resolves to $real" >&2; return 1 ;;
		esac
	fi
	return 0
}

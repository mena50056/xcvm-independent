package horussource

import (
	"context"
	"errors"
	"net/url"
	"path/filepath"
	"regexp"
	"strings"
	"unicode"
)

var durationArg = regexp.MustCompile(`^[0-9]+(?:\.[0-9]+)?[smhd]?$`)

// Inputs reads literal -i arguments for a local privacy inventory. Returned
// strings stay in the caller and must not be printed or included in reports.
func Inputs(command string) ([]string, error) {
	args, err := commandWords(command)
	if err != nil {
		return nil, err
	}
	var out []string
	for i := 0; i < len(args); i++ {
		if args[i] == "-i" {
			if i+1 >= len(args) {
				return nil, errors.New("missing source argument")
			}
			i++
			out = append(out, args[i])
		}
	}
	return out, nil
}

// ValidateCommands checks every command of a protected supervisor spec,
// including FFprobe and backups. It never executes shell text or opens origins.
// Legacy-only commands keep their existing policy.
func ValidateCommands(ctx context.Context, commands []string) error {
	protected := false
	for _, command := range commands {
		protected = protected || strings.Contains(strings.ToLower(command), "horus:")
	}
	if !protected {
		active, err := Active()
		if err != nil {
			return err
		}
		if active {
			for _, command := range commands {
				if command == "" {
					continue
				}
				inputs, err := Inputs(command)
				if err != nil {
					return errors.New("horus: unsupported active-node command framing")
				}
				for _, input := range inputs {
					if strings.Contains(input, "://") && !LocalRelay(input) {
						return errors.New("horus: active node refused a plaintext source command")
					}
				}
			}
		}
		return nil
	}
	for _, command := range commands {
		if strings.TrimSpace(command) == "" {
			continue
		}
		args, err := commandWords(command)
		if err != nil || len(args) == 0 {
			return errors.New("horus: unsupported protected command framing")
		}
		if filepath.Base(args[0]) == "timeout" {
			if len(args) < 3 || !durationArg.MatchString(args[1]) {
				return errors.New("horus: unsupported protected probe framing")
			}
			args = args[2:]
		}
		binary := args[0]
		switch filepath.Base(binary) {
		case "xc_fanout":
			if len(args) < 2 || args[1] != "remux" {
				return errors.New("horus: invalid protected native producer")
			}
			if err := RequireNative(ctx, binary); err != nil {
				return err
			}
		case "ffmpeg":
			if err := RequireInputPair(ctx, binary, ""); err != nil {
				return err
			}
		case "ffprobe":
			if err := RequireInputPair(ctx, filepath.Join(filepath.Dir(binary), "ffmpeg"), binary); err != nil {
				return err
			}
		default:
			return errors.New("horus: protected sources require the protected engine")
		}
		inputs := 0
		for i := 1; i < len(args); i++ {
			switch strings.SplitN(args[i], ":", 2)[0] {
			case "-headers", "-user_agent", "-http_proxy", "-cookies":
				return errors.New("horus: fetch credentials must stay inside the protected descriptor")
			case "-i":
				if i+1 >= len(args) {
					return errors.New("horus: protected commands cannot use a plaintext input or backup")
				}
				i++
				if filepath.IsAbs(args[i]) && !strings.Contains(args[i], "://") {
					inputs++
					continue
				}
				if !Protected(args[i]) {
					return errors.New("horus: protected commands cannot use a plaintext input or backup")
				}
				if err := Validate(args[i]); err != nil {
					return err
				}
				inputs++
			}
		}
		if inputs == 0 {
			return errors.New("horus: protected command has no protected input")
		}
	}
	return nil
}

// LocalRelay recognises the authenticated node-local parent-feed endpoint.
func LocalRelay(raw string) bool {
	u, err := url.Parse(raw)
	return err == nil && u.Scheme == "http" && u.Host == "127.0.0.1:31290" && u.User == nil && strings.HasPrefix(u.Path, "/relay/")
}

// commandWords accepts generated literal POSIX quoting, including quoted tee
// output. Expansion and unquoted shell operators are refused.
func commandWords(s string) ([]string, error) {
	var out []string
	var word strings.Builder
	var quote rune
	escaped, started := false, false
	flush := func() {
		if started {
			out = append(out, word.String())
			word.Reset()
			started = false
		}
	}
	for _, r := range s {
		if escaped {
			word.WriteRune(r)
			escaped, started = false, true
			continue
		}
		if quote == '\'' {
			if r == quote {
				quote = 0
			} else {
				word.WriteRune(r)
			}
			continue
		}
		if r == '$' || r == '`' || r == '\n' || r == '\r' {
			return nil, errors.New("shell expansion is not supported")
		}
		if r == '\\' {
			escaped, started = true, true
			continue
		}
		if quote == '"' {
			if r == quote {
				quote = 0
			} else {
				word.WriteRune(r)
			}
			continue
		}
		switch {
		case r == '\'' || r == '"':
			quote, started = r, true
		case unicode.IsSpace(r):
			flush()
		case strings.ContainsRune("&|;<>()", r):
			return nil, errors.New("shell operator is not supported")
		default:
			word.WriteRune(r)
			started = true
		}
	}
	if escaped || quote != 0 {
		return nil, errors.New("unfinished shell word")
	}
	flush()
	return out, nil
}

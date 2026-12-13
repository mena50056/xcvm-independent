package clusteragent

import (
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"strconv"
	"strings"

	"github.com/Vateron-Media/XC_VM_Fanout/internal/horussource"
)

// SourceProtectionReport is a rollout inventory, never a dump of source URLs,
// records, credentials or tokens. It does not stop streams or alter the replica.
type SourceProtectionReport struct {
	Active           bool `json:"active"`
	Records          int  `json:"records"`
	ProtectedSources int  `json:"protected_sources"`
	PlaintextSources int  `json:"plaintext_sources"`
	LocalSources     int  `json:"local_sources"`
	InvalidRecords   int  `json:"invalid_records"`
	Ready            bool `json:"ready"`
}

func SourceProtectionStatus(replicaDir string) (SourceProtectionReport, error) {
	var report SourceProtectionReport
	var err error
	report.Active, err = horussource.Active()
	if err != nil {
		return report, err
	}
	for _, id := range heldStreams(replicaDir) {
		report.Records++
		b, err := os.ReadFile(filepath.Join(streamsDir(replicaDir), strconv.FormatInt(id, 10)+".json"))
		var record struct {
			Data json.RawMessage `json:"data"`
		}
		if err != nil || json.Unmarshal(b, &record) != nil {
			report.InvalidRecords++
			continue
		}
		urls, err := recordSources(record.Data)
		if err != nil {
			report.InvalidRecords++
			continue
		}
		recordInvalid := false
		for _, raw := range urls {
			if horussource.Protected(raw) {
				if _, err := horussource.Decode(raw); err != nil {
					recordInvalid = true
					continue
				}
				report.ProtectedSources++
			} else if strings.Contains(raw, "://") {
				report.PlaintextSources++
			} else {
				report.LocalSources++
			}
		}
		if recordInvalid {
			report.InvalidRecords++
		}
	}
	report.Ready = report.Active && report.PlaintextSources == 0 && report.InvalidRecords == 0
	return report, nil
}

// Both names are accepted because legacy consumers called the stream row info.
func recordSources(data []byte) ([]string, error) {
	var record struct {
		Stream struct {
			Source json.RawMessage `json:"stream_source"`
		} `json:"stream"`
		Info struct {
			Source json.RawMessage `json:"stream_source"`
		} `json:"info"`
		Runtime struct {
			Source *directiveSource `json:"source"`
			Spec   struct {
				Sources []struct {
					Cmd      string `json:"cmd"`
					Fallback string `json:"fallback_cmd"`
					Probe    string `json:"probe_cmd"`
				} `json:"sources"`
			} `json:"spec"`
		} `json:"runtime"`
	}
	if json.Unmarshal(data, &record) != nil {
		return nil, errors.New("invalid stream source record")
	}
	var out []string
	for _, raw := range []json.RawMessage{record.Stream.Source, record.Info.Source} {
		if len(raw) == 0 || string(raw) == "null" {
			continue
		}
		var value string
		if json.Unmarshal(raw, &value) == nil {
			raw = []byte(value)
		}
		var urls []string
		if json.Unmarshal(raw, &urls) != nil {
			return nil, errors.New("invalid stream source list")
		}
		out = append(out, urls...)
	}
	if source := record.Runtime.Source; source != nil {
		out = append(out, source.URLs...)
		if source.UA != "" || source.Proxy != "" || source.Cookie != "" || len(source.Headers) != 0 {
			// A legacy record may hold these. Its source count still reports the
			// pending migration; protected records must never store them outside.
			for _, raw := range out {
				if horussource.Protected(raw) {
					return nil, errors.New("unsealed fetch options in protected record")
				}
			}
		}
	}
	for _, source := range record.Runtime.Spec.Sources {
		for _, command := range []string{source.Cmd, source.Fallback, source.Probe} {
			if command == "" {
				continue
			}
			inputs, err := horussource.Inputs(command)
			if err != nil {
				return nil, errors.New("invalid source command in record")
			}
			out = append(out, inputs...)
		}
	}
	return out, nil
}

func validateProtectedRecord(data []byte) error {
	active, err := horussource.Active()
	if err != nil {
		return err
	}
	if !active {
		return nil
	}
	urls, err := recordSources(data)
	if err != nil {
		return err
	}
	for _, raw := range urls {
		if horussource.Protected(raw) {
			if err := horussource.Validate(raw); err != nil {
				return err
			}
		} else if strings.Contains(raw, "://") {
			return errors.New("horus: active node refused a plaintext source record")
		}
	}
	return nil
}

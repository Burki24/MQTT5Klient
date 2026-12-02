package main

import (
	"bufio"
	"crypto/subtle"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"os/exec"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"
)

type brokerConfiguration struct {
	Token   string
	Command []string
	Bridges map[string]string
}

type bridgeState struct {
	State string `json:"state"`
	Since int64  `json:"since"`
	Error string `json:"error"`
}

type bridgeLog struct {
	mu      sync.Mutex
	states  map[string]bridgeState
	byName  map[string]string
	connack string
	attempt string
	tls     bool
}

const bridgeClient = `([A-Za-z0-9._-]{1,128})`

var (
	bridgeConnected    = regexp.MustCompile(`^Bridge ` + bridgeClient + ` sending (?:SUBSCRIBE|UNSUBSCRIBE)(?: |$)`)
	bridgeConnack      = regexp.MustCompile(`^Received CONNACK on connection ` + bridgeClient + `\.$`)
	bridgeDisconnected = regexp.MustCompile(`^Client ` + bridgeClient + ` (?:\[[^]]*\] )?(disconnected(?:[.:, ]|$)|closed its connection|has exceeded timeout|been disconnected)`)
	bridgeBadSocket    = regexp.MustCompile(`^Bad socket read/write on client ` + bridgeClient + `: `)
	bridgeConnecting   = regexp.MustCompile(`^Connecting bridge (?:\(step [123]\) )?([A-Za-z][A-Za-z0-9_-]{0,31}) \(`)
)

func newBridgeLog(bridges map[string]string, now int64) *bridgeLog {
	observer := &bridgeLog{states: make(map[string]bridgeState), byName: make(map[string]string)}
	for id, name := range bridges {
		observer.states[id] = bridgeState{State: "waiting", Since: now}
		observer.byName[name] = id
	}
	return observer
}

func (observer *bridgeLog) receive(line string) {
	stamp, message, ok := strings.Cut(line, ": ")
	at, err := strconv.ParseInt(stamp, 10, 64)
	if !ok || err != nil {
		observer.connack, observer.attempt, observer.tls = "", "", false
		return
	}
	connack, attempt, tls := observer.connack, observer.attempt, observer.tls
	observer.connack, observer.attempt, observer.tls = "", "", false
	if strings.HasPrefix(message, "Connection Refused: ") && connack != "" {
		reason := strings.ToLower(strings.TrimPrefix(message, "Connection Refused: "))
		failure := "refused"
		if strings.Contains(reason, "authoriz") || strings.Contains(reason, "authoris") || strings.Contains(reason, "password") {
			failure = "authentication"
		}
		observer.change(connack, "disconnected", failure, at)
		return
	}
	if strings.HasPrefix(message, "OpenSSL Error ") || strings.HasPrefix(message, "Error: host name verification failed") {
		observer.tls = true
		return
	}
	if strings.HasPrefix(message, "Error creating bridge: ") && attempt != "" {
		observer.change(attempt, "disconnected", "network", at)
		return
	}
	if match := bridgeConnecting.FindStringSubmatch(message); match != nil {
		observer.attempt = observer.byName[match[1]]
		return
	}
	if match := bridgeConnack.FindStringSubmatch(message); match != nil {
		observer.connack = match[1]
		return
	}
	if match := bridgeConnected.FindStringSubmatch(message); match != nil {
		observer.change(match[1], "connected", "", at)
		return
	}
	match := bridgeDisconnected.FindStringSubmatch(message)
	if match == nil {
		match = bridgeBadSocket.FindStringSubmatch(message)
	}
	if match == nil {
		return
	}
	reason := strings.ToLower(message[len(match[0]):])
	failure := "network"
	if strings.Contains(reason, "tls error") || (tls && strings.Contains(reason, "protocol error")) {
		failure = "tls"
	} else if strings.Contains(reason, "authoriz") || strings.Contains(reason, "authoris") || strings.Contains(reason, "password") {
		failure = "authentication"
	} else if strings.Contains(reason, "protocol error") {
		failure = "protocol"
	}
	observer.change(match[1], "disconnected", failure, at)
}

func (observer *bridgeLog) change(id, next, failure string, at int64) {
	observer.mu.Lock()
	defer observer.mu.Unlock()
	state, ok := observer.states[id]
	if !ok {
		return
	}
	if failure != "" && (failure != "network" || state.State != next || state.Error == "") {
		state.Error = failure
	}
	if state.State != next {
		state.State, state.Since = next, at
	}
	observer.states[id] = state
}

func serveBroker() {
	var config brokerConfiguration
	if json.NewDecoder(io.LimitReader(os.Stdin, 512*1024)).Decode(&config) != nil || len(config.Token) != 64 || len(config.Command) == 0 || len(config.Bridges) == 0 {
		return
	}
	_ = os.Stdin.Close()
	listener, err := net.Listen("tcp4", "127.0.0.1:0")
	if err != nil {
		return
	}
	defer listener.Close()
	broker := exec.Command(config.Command[0], config.Command[1:]...)
	detach(broker)
	stderr, err := broker.StderrPipe()
	if err != nil {
		return
	}
	defer stderr.Close()
	if broker.Start() != nil {
		return
	}
	observer := newBridgeLog(config.Bridges, time.Now().Unix())
	server := http.Server{
		ReadHeaderTimeout: time.Second, WriteTimeout: time.Second, MaxHeaderBytes: 4096,
		Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			if r.Method != http.MethodPost || subtle.ConstantTimeCompare([]byte(r.Header.Get("Authorization")), []byte("Bearer "+config.Token)) != 1 {
				w.WriteHeader(http.StatusForbidden)
				return
			}
			switch r.URL.Path {
			case "/status":
				observer.mu.Lock()
				defer observer.mu.Unlock()
				_ = json.NewEncoder(w).Encode(observer.states)
			case "/stop":
				_ = broker.Process.Kill()
				w.WriteHeader(http.StatusNoContent)
			default:
				w.WriteHeader(http.StatusNotFound)
			}
		}),
	}
	server.SetKeepAlivesEnabled(false)
	if _, err := fmt.Fprintf(os.Stdout, "%d %d\n", broker.Process.Pid, listener.Addr().(*net.TCPAddr).Port); err != nil {
		_ = broker.Process.Kill()
		_ = broker.Wait()
		return
	}
	_ = os.Stdout.Close()
	go func() { _ = server.Serve(listener) }()
	scanner := bufio.NewScanner(stderr)
	scanner.Buffer(make([]byte, 4096), 512*1024)
	for scanner.Scan() {
		observer.receive(scanner.Text())
	}
	if scanner.Err() != nil {
		for id := range config.Bridges {
			observer.change(id, "unknown", "", time.Now().Unix())
		}
		_, _ = io.Copy(io.Discard, stderr)
	}
	_ = broker.Wait()
	_ = server.Close()
}

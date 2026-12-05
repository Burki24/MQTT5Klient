// The transport owns one broker connection. Symcon drives the MQTT session
// through authenticated, short requests to an ephemeral loopback listener.
package main

import (
	"bufio"
	"bytes"
	"context"
	"crypto/subtle"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"os/exec"
	"strconv"
	"strings"
	"sync"
	"time"
)

const (
	packetLimit    = 1024 * 1024
	receiveMaximum = 8
	pollBatchLimit = 8
	connectTimeout = 5 * time.Second
	idleTimeout    = 30 * time.Second
)

type configuration struct {
	Token         string
	Address       string
	TLS           *tlsSettings
	WebSocketPath string
}

type tlsSettings struct {
	Host        string
	VerifyPeer  bool
	VerifyHost  bool
	CAFile      string
	Certificate string
	Key         string
}

func main() {
	if len(os.Args) > 1 && os.Args[1] == "serve" {
		serve()
		return
	}
	bootstrap()
}

// The launcher exits as soon as the worker obtains its private port. No
// Symcon request or parent pipe is kept open by the running connection.
func bootstrap() {
	input, err := io.ReadAll(io.LimitReader(os.Stdin, 512*1024))
	if err != nil {
		return
	}
	executable, err := os.Executable()
	if err != nil {
		return
	}
	command := exec.Command(executable, "serve")
	detach(command)
	command.Stdin = bytes.NewReader(input)
	stdout, err := command.StdoutPipe()
	if err != nil || command.Start() != nil {
		return
	}
	line, err := bufio.NewReader(stdout).ReadString('\n')
	if err != nil {
		_ = command.Process.Kill()
	}
	_ = stdout.Close()
	_ = command.Process.Release()
	if err == nil {
		fmt.Print(line)
	}
}

func serve() {
	var config configuration
	if json.NewDecoder(io.LimitReader(os.Stdin, 512*1024)).Decode(&config) != nil || len(config.Token) != 64 {
		return
	}
	_ = os.Stdin.Close()
	listener, err := net.Listen("tcp4", "127.0.0.1:0")
	if err != nil {
		return
	}
	defer listener.Close()
	fmt.Println(listener.Addr().(*net.TCPAddr).Port)
	_ = os.Stdout.Close()

	relay := &transport{
		token: config.Token, lastCall: time.Now(), stop: make(chan struct{}),
		start: make(chan string, 1), incoming: make(chan frame, 2), outgoing: make(chan outgoingFrame, receiveMaximum),
		held: make(map[uint16][]byte),
	}
	server := http.Server{
		Handler: relay, ReadHeaderTimeout: time.Second, ReadTimeout: 2 * time.Second,
		WriteTimeout: 2 * time.Second, MaxHeaderBytes: 4096,
	}
	server.SetKeepAlivesEnabled(false)
	brokerContext, cancelBroker := context.WithCancel(context.Background())
	defer cancelBroker()
	brokerDone := make(chan struct{})
	go func() {
		defer close(brokerDone)
		relay.connect(brokerContext, config)
	}()
	serverDone := make(chan struct{})
	go func() {
		defer close(serverDone)
		_ = server.Serve(listener)
	}()

	relay.waitForStop(serverDone)
	cancelBroker()
	// Let the stop request acknowledge the write and close the broker socket before process exit.
	shutdownContext, cancelShutdown := context.WithTimeout(context.Background(), time.Second)
	defer cancelShutdown()
	if server.Shutdown(shutdownContext) != nil {
		_ = server.Close()
	}
	<-brokerDone
}

type frame struct {
	wire []byte
	err  string
}

type outgoingFrame struct {
	wire []byte
	done chan bool
}

type transport struct {
	token    string
	mu       sync.Mutex
	lastCall time.Time
	stop     chan struct{}
	start    chan string
	ready    bool
	failure  string
	current  []byte
	pending  *frame
	held     map[uint16][]byte
	incoming chan frame
	outgoing chan outgoingFrame
	window   receiveWindow
}

func (t *transport) waitForStop(serverDone <-chan struct{}) {
	ticker := time.NewTicker(time.Second)
	defer ticker.Stop()
	for {
		select {
		case <-t.stop:
			return
		case <-serverDone:
			return
		case <-ticker.C:
			t.mu.Lock()
			expired := time.Since(t.lastCall) > idleTimeout
			t.mu.Unlock()
			if expired {
				return
			}
		}
	}
}

func (t *transport) connect(ctx context.Context, config configuration) {
	dialer := net.Dialer{Timeout: connectTimeout}
	socket, err := dialer.DialContext(ctx, "tcp", config.Address)
	if err != nil {
		t.start <- "tcp-open"
		return
	}
	tcp := socket.(*net.TCPConn)
	closeSocket := sync.OnceFunc(func() { _ = tcp.Close() })
	stopClosing := context.AfterFunc(ctx, closeSocket)
	defer func() {
		stopClosing()
		closeSocket()
	}()
	if config.TLS != nil {
		options, err := config.TLS.configuration()
		if err != nil {
			t.start <- "tls-open"
			return
		}
		secure := tls.Client(socket, options)
		_ = socket.SetDeadline(time.Now().Add(connectTimeout))
		if secure.Handshake() != nil {
			t.start <- "tls-open"
			return
		}
		_ = socket.SetDeadline(time.Time{})
		socket = secure
	}
	if config.WebSocketPath != "" {
		stream, err := openWebSocket(socket, config.Address, config.WebSocketPath, config.TLS != nil)
		if err != nil {
			t.start <- "websocket-open"
			return
		}
		defer stream.Close()
		socket = stream
	}
	t.start <- ""
	go t.write(ctx, socket, tcp.CloseWrite)
	reader := bufio.NewReader(socket)
	defer close(t.incoming)
	for {
		wire, cause := readFrame(reader)
		if cause == "" && !t.window.accept(wire) {
			wire, cause = nil, "receive-maximum"
		}
		select {
		case t.incoming <- frame{wire, cause}:
		case <-ctx.Done():
			return
		}
		if cause != "" {
			// Leave the socket open briefly so the controller can send the MQTT error before closing.
			if cause != "tcp-closed" {
				<-ctx.Done()
			}
			return
		}
	}
}

func (t *transport) write(ctx context.Context, socket net.Conn, closeWrite func() error) {
	for {
		select {
		case frame := <-t.outgoing:
			_ = socket.SetWriteDeadline(time.Now().Add(connectTimeout))
			written := t.window.write(socket, frame.wire)
			if frame.done != nil {
				// Queue a TCP FIN after the final MQTT packet has been written.
				frame.done <- written && closeWrite() == nil
				return
			}
			if !written {
				_ = socket.Close()
				return
			}
		case <-ctx.Done():
			return
		}
	}
}

func readFrame(reader *bufio.Reader) ([]byte, string) {
	first, err := reader.ReadByte()
	if err != nil {
		return nil, "tcp-closed"
	}
	header := []byte{first}
	remaining := 0
	for shift := 0; shift < 28; shift += 7 {
		part, err := reader.ReadByte()
		if err != nil {
			return nil, "tcp-closed"
		}
		header = append(header, part)
		remaining |= int(part&127) << shift
		if part&128 == 0 {
			if len(header)+remaining > packetLimit {
				return nil, "packet-size"
			}
			wire := make([]byte, len(header)+remaining)
			copy(wire, header)
			if _, err := io.ReadFull(reader, wire[len(header):]); err != nil {
				return nil, "tcp-closed"
			}
			return wire, ""
		}
	}
	return nil, "packet-length"
}

func (t *transport) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost || subtle.ConstantTimeCompare([]byte(r.Header.Get("Authorization")), []byte("Bearer "+t.token)) != 1 {
		w.WriteHeader(http.StatusForbidden)
		return
	}
	t.mu.Lock()
	defer t.mu.Unlock()
	t.lastCall = time.Now()
	switch r.URL.Path {
	case "/poll":
		t.poll(w, false)
	case "/poll-batch":
		t.poll(w, true)
	case "/send":
		wire, err := io.ReadAll(http.MaxBytesReader(w, r.Body, packetLimit))
		if err != nil || len(wire) == 0 {
			w.WriteHeader(http.StatusBadRequest)
			return
		}
		select {
		case t.outgoing <- outgoingFrame{wire: wire}:
			w.WriteHeader(http.StatusNoContent)
		default:
			w.WriteHeader(http.StatusServiceUnavailable)
		}
	case "/hold", "/release":
		t.acknowledge(w, r)
	case "/stop":
		wire, err := io.ReadAll(http.MaxBytesReader(w, r.Body, 3))
		status := http.StatusNoContent
		if err == nil && (bytes.Equal(wire, []byte{0xe0, 0x00}) ||
			(len(wire) == 3 && wire[0] == 0xe0 && wire[1] == 1 && wire[2] >= 0x80)) {
			done := make(chan bool, 1)
			timer := time.NewTimer(250 * time.Millisecond)
			defer timer.Stop()
			status = http.StatusServiceUnavailable
			select {
			case t.outgoing <- outgoingFrame{wire: wire, done: done}:
				select {
				case ok := <-done:
					if ok {
						status = http.StatusNoContent
					}
				case <-timer.C:
				}
			case <-timer.C:
			}
		}
		w.WriteHeader(status)
		select {
		case <-t.stop:
		default:
			close(t.stop)
		}
	default:
		w.WriteHeader(http.StatusNotFound)
	}
}

func (t *transport) poll(w http.ResponseWriter, batch bool) {
	if !t.ready && t.failure == "" {
		select {
		case t.failure = <-t.start:
			t.ready = t.failure == ""
		default:
			w.WriteHeader(http.StatusAccepted)
			return
		}
	}
	t.current = nil
	if t.failure == "" {
		if packet, ok := t.nextFrame(); ok {
			if packet.err != "" {
				t.failure = packet.err
			} else if batch && isQoSZeroPublication(packet.wire) {
				t.pollPublications(w, packet.wire)
				return
			} else {
				t.current = packet.wire
				writeFrame(w, packet.wire)
				return
			}
		}
	}
	if t.failure != "" {
		w.WriteHeader(http.StatusBadGateway)
		_, _ = io.WriteString(w, t.failure)
		return
	}
	w.WriteHeader(http.StatusNoContent)
}

func (t *transport) nextFrame() (frame, bool) {
	if t.pending != nil {
		packet := *t.pending
		t.pending = nil
		return packet, true
	}
	select {
	case packet, ok := <-t.incoming:
		if !ok {
			return frame{err: "tcp-closed"}, true
		}
		return packet, true
	default:
		return frame{}, false
	}
}

func isQoSZeroPublication(wire []byte) bool {
	return len(wire) != 0 && wire[0]&0xfe == 0x30
}

func (t *transport) pollPublications(w http.ResponseWriter, first []byte) {
	packets := [][]byte{first}
	size := len(first)
	for len(packets) < pollBatchLimit {
		packet, ok := t.nextFrame()
		if !ok {
			break
		}
		if packet.err != "" || !isQoSZeroPublication(packet.wire) || size+len(packet.wire) > packetLimit {
			t.pending = &packet
			break
		}
		packets = append(packets, packet.wire)
		size += len(packet.wire)
	}
	if len(packets) == 1 {
		t.current = first
		writeFrame(w, first)
		return
	}
	w.Header().Set("Content-Type", "application/octet-stream")
	w.Header().Set("Content-Length", strconv.Itoa(size))
	w.WriteHeader(http.StatusPartialContent)
	for _, wire := range packets {
		_, _ = w.Write(wire)
	}
}

func (t *transport) acknowledge(w http.ResponseWriter, r *http.Request) {
	query := r.URL.Query()
	number, err := strconv.ParseUint(query.Get("id"), 10, 16)
	if err != nil || number == 0 {
		w.WriteHeader(http.StatusBadRequest)
		return
	}
	id := uint16(number)
	if r.URL.Path == "/hold" {
		if _, exists := t.held[id]; !exists && len(t.held) < receiveMaximum && t.current != nil {
			t.held[id] = t.current
		}
	} else {
		wire := t.held[id]
		delete(t.held, id)
		if wire != nil && query.Get("deliver") == "1" {
			writeFrame(w, wire)
			return
		}
	}
	w.WriteHeader(http.StatusNoContent)
}

func writeFrame(w http.ResponseWriter, wire []byte) {
	w.Header().Set("Content-Type", "application/octet-stream")
	w.Header().Set("Content-Length", strconv.Itoa(len(wire)))
	_, _ = w.Write(wire)
}

func (s *tlsSettings) configuration() (*tls.Config, error) {
	config := &tls.Config{ServerName: strings.TrimSuffix(s.Host, "."), MinVersion: tls.VersionTLS12}
	if s.CAFile != "" && s.VerifyPeer {
		pem, err := os.ReadFile(s.CAFile)
		config.RootCAs = x509.NewCertPool()
		if err != nil || !config.RootCAs.AppendCertsFromPEM(pem) {
			return nil, errors.New("invalid CA")
		}
	}
	if s.Certificate != "" {
		keyPair, err := tls.X509KeyPair([]byte(s.Certificate), []byte(s.Key))
		if err != nil {
			return nil, err
		}
		config.Certificates = []tls.Certificate{keyPair}
	}
	if s.VerifyPeer && s.VerifyHost {
		return config, nil
	}
	config.InsecureSkipVerify = true // The separately selected checks are applied below.
	config.VerifyConnection = func(state tls.ConnectionState) error {
		if s.VerifyHost {
			return state.PeerCertificates[0].VerifyHostname(config.ServerName)
		}
		if s.VerifyPeer {
			options := x509.VerifyOptions{Roots: config.RootCAs, Intermediates: x509.NewCertPool()}
			for _, certificate := range state.PeerCertificates[1:] {
				options.Intermediates.AddCert(certificate)
			}
			_, err := state.PeerCertificates[0].Verify(options)
			return err
		}
		return nil
	}
	return config, nil
}

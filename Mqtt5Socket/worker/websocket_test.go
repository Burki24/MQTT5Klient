package main

import (
	"bufio"
	"bytes"
	"context"
	"net"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"github.com/coder/websocket"
)

func TestWebSocketCarriesMQTTAsBinaryStream(t *testing.T) {
	broker := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.RequestURI() != "/mqtt/house?tenant=home" || r.Header.Get("Sec-WebSocket-Protocol") != "mqtt" {
			http.Error(w, "unexpected MQTT WebSocket request", http.StatusBadRequest)
			return
		}
		peer, err := websocket.Accept(w, r, &websocket.AcceptOptions{Subprotocols: []string{"mqtt"}})
		if err != nil {
			return
		}
		defer peer.CloseNow()
		ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
		defer cancel()
		typ, publish, err := peer.Read(ctx)
		if err != nil || typ != websocket.MessageBinary || !bytes.Equal(publish, []byte{0xc0, 0x00}) {
			return
		}
		// Split CONNACK across fragments and messages, then coalesce its end with PINGRESP.
		fragment, err := peer.Writer(ctx, websocket.MessageBinary)
		if err != nil {
			return
		}
		if _, err := fragment.Write([]byte{0x20, 0x03}); err != nil {
			return
		}
		if _, err := fragment.Write([]byte{0x00}); err != nil {
			return
		}
		if fragment.Close() != nil ||
			peer.Write(ctx, websocket.MessageBinary, []byte{0x00, 0x00, 0xd0, 0x00}) != nil {
			return
		}
		if peer.Write(ctx, websocket.MessageText, []byte("not MQTT")) != nil {
			return
		}
		_, _, _ = peer.Read(ctx)
	}))
	defer broker.Close()

	address := strings.TrimPrefix(broker.URL, "http://")
	socket, err := net.DialTimeout("tcp", address, time.Second)
	if err != nil {
		t.Fatal(err)
	}
	defer socket.Close()
	stream, err := openWebSocket(socket, address, "/mqtt/house?tenant=home", false)
	if err != nil {
		t.Fatal(err)
	}
	defer stream.Close()
	_ = stream.SetDeadline(time.Now().Add(3 * time.Second))
	if _, err := stream.Write([]byte{0xc0, 0x00}); err != nil {
		t.Fatal(err)
	}
	reader := bufio.NewReader(stream)
	for _, expected := range [][]byte{{0x20, 0x03, 0x00, 0x00, 0x00}, {0xd0, 0x00}} {
		packet, failure := readFrame(reader)
		if failure != "" || !bytes.Equal(packet, expected) {
			t.Fatalf("readFrame = %x, %s; expected %x", packet, failure, expected)
		}
	}
	if _, err := reader.ReadByte(); err == nil {
		t.Fatal("the connection accepted a WebSocket text message")
	}
}

func TestWebSocketRequiresMQTTSubprotocol(t *testing.T) {
	broker := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		peer, err := websocket.Accept(w, r, nil)
		if err == nil {
			defer peer.CloseNow()
			ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
			defer cancel()
			_, _, _ = peer.Read(ctx)
		}
	}))
	defer broker.Close()

	address := strings.TrimPrefix(broker.URL, "http://")
	socket, err := net.DialTimeout("tcp", address, time.Second)
	if err != nil {
		t.Fatal(err)
	}
	defer socket.Close()
	if stream, err := openWebSocket(socket, address, "/mqtt", false); err == nil {
		_ = stream.Close()
		t.Fatal("the connection accepted an upgrade without the mqtt subprotocol")
	}
}

package main

import (
	"io"
	"testing"
)

func TestReceiveWindowReleasesOnlyAcknowledgedPublications(t *testing.T) {
	window := receiveWindow{}
	publish := func(header, id byte) bool {
		return window.accept([]byte{header, 6, 0, 1, 't', 0, id, 0})
	}
	for id := byte(1); id < receiveMaximum; id++ {
		if !publish(0x34, id) {
			t.Fatalf("QoS 2 publication %d was rejected", id)
		}
	}
	if !publish(0x32, receiveMaximum) || publish(0x34, receiveMaximum+1) {
		t.Fatal("an unacknowledged QoS 1 publication must occupy the last slot")
	}

	for _, ack := range [][]byte{
		{0x50, 2, 0, 1},                  // A successful PUBREC needs a later PUBCOMP.
		{0x70, 2, 0, receiveMaximum},     // PUBCOMP cannot release QoS 1.
		{0x70, 2, 0, receiveMaximum + 1}, // An old PUBREL may have no slot on this connection.
	} {
		if !window.write(io.Discard, ack) || publish(0x34, receiveMaximum+1) {
			t.Fatalf("unrelated acknowledgement %x opened a slot", ack)
		}
	}
	if window.write(receiveWindowShortWriter{}, []byte{0x40, 2, 0, receiveMaximum}) ||
		publish(0x34, receiveMaximum+1) {
		t.Fatal("a partially written PUBACK opened a slot")
	}
	if !window.write(io.Discard, []byte{0x40, 2, 0, receiveMaximum}) || !publish(0x34, receiveMaximum+1) {
		t.Fatal("a complete PUBACK must open a slot for QoS 2")
	}
	if !window.write(io.Discard, []byte{0x70, 2, 0, 1}) || !publish(0x32, receiveMaximum+2) {
		t.Fatal("a complete PUBCOMP must open a slot for QoS 1")
	}
}

type receiveWindowShortWriter struct{}

func (receiveWindowShortWriter) Write(packet []byte) (int, error) {
	return len(packet) - 1, io.ErrShortWrite
}

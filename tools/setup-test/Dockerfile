# A stand-in for a Raspberry Pi for the setup assistant's test: Debian with systemd, an SSH
# server and a user "pi" (password "raspberry") who may use sudo with that password.
#   docker build -t labeler-pi tools/setup-test
#   docker run -d --privileged --cgroupns=host -v /sys/fs/cgroup:/sys/fs/cgroup:rw -p 2222:22 -p 8631:8631 labeler-pi
FROM debian:bookworm
RUN echo 'Acquire::Retries "5";' > /etc/apt/apt.conf.d/80-retries \
 && apt-get update \
 && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends systemd systemd-sysv openssh-server sudo \
 && rm -rf /var/lib/apt/lists/* \
 && useradd --create-home --shell /bin/bash --groups sudo pi \
 && echo 'pi:raspberry' | chpasswd \
 && systemctl enable ssh
STOPSIGNAL SIGRTMIN+3
CMD ["/lib/systemd/systemd"]

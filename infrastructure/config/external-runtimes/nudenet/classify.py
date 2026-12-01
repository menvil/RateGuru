"""
NudeNet 640m on the frames it is given, for RateGuru's content classifier.

    rateguru-nudenet FRAME [FRAME ...]

install-bootstrap-runtime installs this file next to the model (640m.onnx)
and the virtual environment holding NudeNet's packages, and puts
rateguru-nudenet on the PATH to run it. The application runs it with the
JPEG frames it took of one photo or video.

Prints one JSON object on stdout, with the model and, per frame in the order
given, the highest score of each body-part class NudeNet found at 0.2 or
more (its own floor):

    {"model": "640m", "frames": [{"FEMALE_BREAST_EXPOSED": 0.8731, "FACE_FEMALE": 0.71}, {}]}

NudeNet's own reading of an image and of the model's output are used as they
are, so the scores are those the project's benchmark measured. Runs on the
CPU, two threads at most in ONNX Runtime, OpenCV and numpy alike, so a
classification never takes every core from the web and queue workers beside
it.

Exit status: 0 with the JSON; 64 when no frame is named; 2 when a frame
cannot be read, with a line on stderr saying which by its position, never by
its path. Anything else that fails is Python's own traceback and status 1.
"""
import json
import os
import sys

HERE = os.path.dirname(os.path.realpath(__file__))
MODEL = os.path.join(HERE, "640m.onnx")
RESOLUTION = 640
THREADS = 2


def main(frames):
    if not frames:
        print("usage: rateguru-nudenet FRAME [FRAME ...]", file=sys.stderr)
        return 64

    # OpenCV warns on stderr about a file it cannot read, naming its path;
    # a frame that cannot be read is said here, by its position.
    os.environ["OPENCV_LOG_LEVEL"] = "SILENT"
    # The thread pools numpy's BLAS and OpenCV start on import take every
    # core unless told otherwise; ONNX Runtime's is capped below.
    for variable in ("OMP_NUM_THREADS", "OPENBLAS_NUM_THREADS"):
        os.environ[variable] = str(THREADS)

    import cv2
    import onnxruntime
    from nudenet import nudenet

    cv2.setNumThreads(THREADS)

    options = onnxruntime.SessionOptions()
    options.intra_op_num_threads = THREADS
    options.inter_op_num_threads = 1
    session = onnxruntime.InferenceSession(MODEL, sess_options=options, providers=["CPUExecutionProvider"])
    input_name = session.get_inputs()[0].name

    answers = []
    for position, path in enumerate(frames, 1):
        try:
            if not os.path.isfile(path):
                raise FileNotFoundError
            blob, x_ratio, y_ratio, x_pad, y_pad, width, height = nudenet._read_image(path, RESOLUTION)
        except Exception:
            print(f"frame {position} could not be read", file=sys.stderr)
            return 2

        output = session.run(None, {input_name: blob})
        best = {}
        for found in nudenet._postprocess(output, x_pad, y_pad, x_ratio, y_ratio, width, height, RESOLUTION, RESOLUTION):
            best[found["class"]] = max(best.get(found["class"], 0.0), round(float(found["score"]), 4))
        answers.append(best)

    json.dump({"model": "640m", "frames": answers}, sys.stdout, sort_keys=True)
    sys.stdout.write("\n")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))

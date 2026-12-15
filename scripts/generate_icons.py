"""
Generate all icon sizes from the new Yadeto logo.
Also extracts dominant colors for palette.
"""
from PIL import Image, ImageDraw
import os, shutil

SRC = r"C:\Users\Asus\.gemini\antigravity\brain\41a952de-69a6-4e12-b64b-6374d92cd12a\.user_uploaded\media_1794996788983_2f5b70ed.jpg"
# Wait - user attached new image in this message. Let me check the new image path.
# The new logo is the calendar+clock image. Let me find it.
import glob

brain_dir = r"C:\Users\Asus\.gemini\antigravity\brain\41a952de-69a6-4e12-b64b-6374d92cd12a\.user_uploaded"
files = glob.glob(brain_dir + "\\*.jpg") + glob.glob(brain_dir + "\\*.png") + glob.glob(brain_dir + "\\*.jpeg")
print("Available images:", files)
